<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\Auth\ActorContext;
use App\Models\User;
use App\Repositories\MailboxRepository;
use App\Repositories\MessageRepository;
use App\Support\Cache;
use App\Support\Cast;
use App\Support\PageResponses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Mailbox mutation handlers (moveordel bulk actions, editmailboxes2,
 * deletemessage). Extracted from MessageService to keep both classes
 * under the 400-line ratchet.
 */
final class MessageMailboxService
{
    public function __construct(
        private readonly MessageRepository $messageRepository,
        private readonly MailboxRepository $mailboxRepository,
    ) {}

    public function handleMoveOrDel(Request $request): RedirectResponse
    {
        $user = ActorContext::current()->user;
        if (! $user instanceof User) {
            PageResponses::abort('Error', 'Permission denied.');
        }
        $userId = (int) $user->id;

        $pmId = Cast::toInt($request->input('id', 0));
        $pmBox = Cast::toInt($request->input('box', 0));
        $pmMessages = array_map(fn ($v) => Cast::toInt($v), (array) $request->input('messages', []));

        if ($request->has('markread')) {
            if ($pmId > 0) {
                $updated = $this->messageRepository->markAsRead($pmId, $userId);
            } else {
                if ($pmMessages === []) {
                    throw ValidationException::withMessages(['messages' => __('functions.select_at_least_one_record')]);
                }
                $updated = $this->messageRepository->markAsRead($pmMessages, $userId);
            }
            Cache::clearInboxCount($userId);
            if ($updated == 0) {
                PageResponses::abort(__('messages.std_error'), __('messages.std_cannot_mark_messages'));
            }

            return redirect("/web/messages?action=viewmailbox&box={$pmBox}");
        }

        if ($request->has('move')) {
            if ($pmId > 0) {
                $updated = $this->messageRepository->moveMessages($pmId, $userId, $pmBox);
            } else {
                $updated = $this->messageRepository->moveMessages($pmMessages, $userId, $pmBox);
            }
            if ($updated == 0) {
                PageResponses::abort(__('messages.std_error'), __('messages.std_cannot_move_messages'));
            }
            Cache::clearInboxCount($userId);
            Cache::forgetWithLocales('user_'.$userId.'_outbox_count');

            return redirect("/web/messages?action=viewmailbox&box={$pmBox}");
        }

        if ($request->has('delete')) {
            if ($pmId > 0) {
                $deletedCount = $this->messageRepository->deleteSingleMessage($pmId, $userId) ? 1 : 0;
            } else {
                if ($pmMessages === []) {
                    throw ValidationException::withMessages(['messages' => __('messages.std_no_message_selected')]);
                }
                $deletedCount = $this->messageRepository->deleteMultipleMessages($pmMessages, $userId);
            }
            Cache::clearInboxCount($userId);
            Cache::forgetWithLocales('user_'.$userId.'_outbox_count');
            if ($deletedCount == 0) {
                PageResponses::abort(__('messages.std_error'), __('messages.std_cannot_delete_messages'));
            }

            return redirect('/web/messages?action=viewmailbox');
        }
        throw ValidationException::withMessages(['action' => __('messages.std_no_action')]);
    }

    public function handleEditMailboxes(Request $request): RedirectResponse
    {
        $user = ActorContext::current()->user;
        if (! $user instanceof User) {
            PageResponses::abort('Error', 'Permission denied.');
        }
        $userId = (int) $user->id;

        $action2 = Cast::toStr($request->input('action2', ''));

        if ($action2 === 'add') {
            $this->mailboxRepository->addMailboxes($userId, [
                $request->input('new1'),
                $request->input('new2'),
                $request->input('new3'),
            ]);

            return redirect('/web/messages?action=editmailboxes');
        }

        if ($action2 === 'edit') {
            $pmBoxes = $this->mailboxRepository->getUserMailboxes($userId)->keyBy('id');
            if ($pmBoxes->isEmpty()) {
                PageResponses::abort(__('messages.std_error'), __('messages.text_no_mailboxes_to_edit'));
            }
            // Iterate the submitted edit{id} fields rather than the live
            // mailbox list: a stale form must not touch folders created
            // after it was rendered. An emptied field is the explicit
            // delete action; keys absent from the submission are skipped.
            $deletedAny = false;
            foreach ($request->all() as $key => $value) {
                if (! is_string($key) || ! preg_match('/^edit(\d+)$/', $key, $m) || ! is_scalar($value)) {
                    continue;
                }
                $pmBox = $pmBoxes->get((int) $m[1]);
                if ($pmBox === null) {
                    continue;
                }
                $newValue = trim((string) $value);
                if ($newValue !== '' && $newValue !== $pmBox->name) {
                    $this->mailboxRepository->updateMailbox($userId, Cast::toInt($pmBox->id), $newValue);
                } elseif ($newValue === '') {
                    $this->mailboxRepository->deleteMailbox($userId, Cast::toInt($pmBox->id), Cast::toInt($pmBox->boxnumber));
                    $deletedAny = true;
                }
            }
            if ($deletedAny) {
                // Deleting a box hides its receiver-side rows (location = 0),
                // which the unread/inbox counters exclude — drop the cached counts.
                Cache::clearInboxCount($userId);
            }

            return redirect('/web/messages?action=editmailboxes');
        }

        throw ValidationException::withMessages(['action' => __('messages.std_no_action')]);
    }

    public function handleDeleteMessage(Request $request): RedirectResponse
    {
        $user = ActorContext::current()->user;
        if (! $user instanceof User) {
            PageResponses::abort('Error', 'Permission denied.');
        }
        $userId = (int) $user->id;

        $pmId = Cast::toInt($request->input('id', 0));
        $message = $this->messageRepository->deleteSingleMessage($pmId, $userId);
        if (! $message) {
            throw ValidationException::withMessages(['id' => __('messages.std_no_message_id')]);
        }
        Cache::clearInboxCount($userId);
        Cache::forgetWithLocales('user_'.$userId.'_outbox_count');

        return redirect('/web/messages?action=viewmailbox&id='.Cast::toInt($message['location'] ?? null));
    }
}
