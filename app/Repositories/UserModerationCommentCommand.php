<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\BonusLedgerServiceInterface;
use App\Enums\BusinessType;
use App\Enums\ModerationAction;
use App\Exceptions\NexusException;
use App\Models\Message;
use App\Models\User;
use App\Models\UserModifyLog;
use App\Support\Format;
use App\Support\Locale;
use App\Support\Logger;
use App\Support\UserPartitionSync;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Moderation comment and numeric field adjustment commands.
 */
final class UserModerationCommentCommand
{
    public function __construct(
        private readonly BonusLedgerServiceInterface $bonusLedger,
    ) {}

    /**
     * Get the latest moderation comment for a user.
     *
     * Since the `modcomment` column was dropped in migration
     * 2025_01_18_235747, moderation comments are stored in
     * `user_modify_logs` via the `modifyLogs()` relationship.
     */
    public function getModComment(int $id): string
    {
        $user = User::query()->findOrFail((int) $id);

        $content = $user->modifyLogs()->orderByDesc('id')->value('content');

        return is_scalar($content) ? (string) $content : '';
    }

    /**
     * @param  mixed  $action
     * @param  mixed  $field
     * @param  mixed  $value
     * @param  mixed  $reason
     */
    public function incrementDecrement(User $operator, User $targetUser, $action, $field, $value, $reason = ''): bool
    {
        $field = is_scalar($field) ? (string) $field : '';
        $action = is_scalar($action) ? (string) $action : '';
        $reason = is_scalar($reason) ? (string) $reason : '';
        $valueAtomic = is_numeric($value) ? (float) $value : 0.0;
        $fieldMap = [
            'uploaded' => 'uploaded',
            'downloaded' => 'downloaded',
            'seedbonus' => 'seedbonus',
            'invites' => 'invites',
            'attendance_card' => 'attendance_card',
        ];
        if (! isset($fieldMap[$field])) {
            throw new \InvalidArgumentException("Invalid field: $field, only support: ".implode(', ', array_keys($fieldMap)));
        }
        $sourceField = $fieldMap[$field];
        $uid = (int) $targetUser->id;
        $oldRaw = $targetUser->{$sourceField};
        $old = is_numeric($oldRaw) ? (float) $oldRaw : 0.0;
        $formatSize = false;
        if (in_array($field, ['uploaded', 'downloaded'])) {
            // Frontend unit: GB
            $valueAtomic = $valueAtomic * 1024 * 1024 * 1024;
            $formatSize = true;
        }
        $actionEnum = ModerationAction::tryFrom($action);
        if ($actionEnum === null) {
            throw new \InvalidArgumentException("Invalid action: $action.");
        }
        if ($actionEnum === ModerationAction::INCREMENT) {
            $new = $old + abs($valueAtomic);
        } else {
            $new = $old - abs($valueAtomic);
        }
        if ($new < 0) {
            throw new NexusException("New value($new) lt 0");
        }
        // for administrator, use english
        $modCommentText = Locale::trans('message.field_value_change_message_body', ['field' => Locale::trans("user.labels.{$sourceField}", [], 'en'), 'operator' => $operator->username, 'old' => $formatSize ? Format::size((float) $old) : $old, 'new' => $formatSize ? Format::size((float) $new) : $new, 'reason' => $reason], 'en');
        Logger::writeWithContext((string) "user: {$uid}, {$modCommentText}", (string) 'alert', (bool) false);
        $update = [
            $sourceField => $new,
            //            'modcomment' => DB::raw("if(modcomment = '', '$modCommentText', concat_ws('\n', '$modCommentText', modcomment))"),
        ];
        $locale = $targetUser->locale;
        $fieldLabel = Locale::trans("user.labels.{$sourceField}", [], $locale);
        $msg = Locale::trans('message.field_value_change_message_body', ['field' => $fieldLabel, 'operator' => $operator->username, 'old' => $formatSize ? Format::size((float) $old) : $old, 'new' => $formatSize ? Format::size((float) $new) : $new, 'reason' => $reason], $locale);
        $message = [
            'sender' => null,
            'receiver' => $targetUser->id,
            'subject' => Locale::trans('message.field_value_change_message_subject', ['field' => $fieldLabel], $locale),
            'msg' => $msg,
            'added' => Carbon::now(),
        ];
        DB::transaction(function () use ($uid, $sourceField, $old, $update, $message, $modCommentText, $actionEnum, $valueAtomic, $targetUser, $reason, $operator) {
            // Serialize against BonusLedgerService debits/credits on the
            // same row — the CAS below still guards against a stale $old,
            // and the lock makes concurrent adjustments wait rather than
            // collide mid-transaction.
            DB::table('users')->where('id', $uid)->lockForUpdate()->value('id');
            if ($sourceField === 'seedbonus') {
                // Audit5 N22: bonus adjustments must leave a bonus_logs
                // row — route them through the ledger instead of the bare
                // column overwrite.
                $comment = "by {$operator->username}: {$reason}";
                if ($actionEnum === ModerationAction::INCREMENT) {
                    $this->bonusLedger->credit($uid, abs($valueAtomic), BusinessType::STAFF_ADJUSTMENT, $comment);
                } else {
                    $this->bonusLedger->debit($targetUser, abs($valueAtomic), BusinessType::STAFF_ADJUSTMENT, $comment);
                }
            } else {
                $affectedRows = User::query()
                    ->where('id', $uid)
                    ->where($sourceField, $old)
                    ->update($update);
                if ($affectedRows != 1) {
                    throw new \RuntimeException("Change fail, affected rows != 1($affectedRows)");
                }
                // Audit5 N23: builder updates bypass the partition observer —
                // mirror the change explicitly (no-op for non-partitioned columns).
                UserPartitionSync::sync($uid, $update);
            }
            Message::query()->insert($message);
            UserModifyLog::query()->insert([
                'user_id' => $uid,
                'content' => $modCommentText,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        });

        return true;
    }
}
