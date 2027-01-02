<?php

declare(strict_types=1);

namespace App\Models\Traits;

use App\Enums\TorrentVisible;
use App\Models\Torrent;
use Illuminate\Database\Eloquent\Builder;

/**
 * Query scopes for the Torrent model.
 */
trait HasTorrentScopes
{
    /**
     * @param  Builder<Torrent>  $query
     */
    public function scopeNormal(Builder $query): void
    {
        $query->where('visible', TorrentVisible::YES->value)->where('banned', self::BANNED_NO);
    }
}
