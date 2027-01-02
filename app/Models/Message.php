<?php

declare(strict_types=1);

/**
 * @property int $id
 * @property int|null $sender
 * @property int $receiver
 * @property string|null $added
 * @property string $subject
 * @property string $msg
 * @property bool $unread
 * @property int $location
 * @property bool $saved
 */

namespace App\Models;

use App\Events\MessageCreated;
use App\Support\Cache;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends NexusModel
{
    /** @var string */
    protected $table = 'messages';

    /** @var list<string> */
    protected $fillable = [
        'sender', 'receiver', 'added', 'subject', 'msg', 'unread', 'location', 'saved',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'added' => 'datetime',
        'unread' => 'boolean',
        'saved' => 'boolean',
    ];

    /** @return  BelongsTo<User, $this, User> */
    public function send_user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender')->withDefault(['id' => 0, 'username' => 'System']);
    }

    /** @param  array<string, mixed>  $data */
    public static function add(array $data): self
    {
        $message = self::query()->create($data);
        // Audit5 K5: invalidate only after the write lands (see
        // MessageRepository::store).
        Cache::clearInboxCount(Cast::toInt($data['receiver'] ?? 0));
        event(new MessageCreated($message));

        return $message;
    }
}
