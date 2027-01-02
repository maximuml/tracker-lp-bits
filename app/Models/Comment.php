<?php

declare(strict_types=1);

/**
 * @property int $id
 * @property int $user
 * @property int $torrent
 * @property string|null $added
 * @property string|null $text
 * @property string|null $ori_text
 * @property int $editedby
 * @property string|null $editdate
 * @property int $offer
 * @property int $request
 * @property bool $anonymous
 */

namespace App\Models;

use App\Enums\CommentType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Comment extends NexusModel
{
    /** @var array<string, string> */
    protected $casts = [
        'added' => 'datetime',
        'editdate' => 'datetime',
        'anonymous' => 'boolean',
    ];

    /** @var list<string> */
    protected $fillable = ['user', 'torrent', 'added', 'text', 'ori_text', 'editedby', 'editdate', 'offer', 'anonymous'];

    const TYPE_MAPS = [
        CommentType::TORRENT->value => [
            'model' => Torrent::class,
            'foreign_key' => 'torrent',
            'target_name_field' => 'name',
            'target_script' => '/web/details/%s',
        ],
        CommentType::OFFER->value => [
            'model' => Offer::class,
            'foreign_key' => 'offer',
            'target_name_field' => 'name',
            'target_script' => '/web/offers?id=%s&off_details=1',
        ],
    ];

    /** @return  BelongsTo<User, $this, User|null> */
    public function create_user()
    {
        return $this->belongsTo(User::class, 'user')->withDefault(User::getDefaultUserAttributes());
    }

    /** @return  BelongsTo<User, $this, User|null> */
    public function update_user()
    {
        return $this->belongsTo(User::class, 'editedby')->withDefault(User::getDefaultUserAttributes());
    }
}
