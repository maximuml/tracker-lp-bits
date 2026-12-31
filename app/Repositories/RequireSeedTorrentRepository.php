<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\RequireSeedTorrent;
use App\Models\Setting;
use App\Models\Torrent;
use App\Models\UserRequireSeedTorrent;
use App\Support\Logger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Redis;

class RequireSeedTorrentRepository extends BaseRepository
{
    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function toStr(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public function autoAddToListCronjob(): void
    {
        $logPrefix = '[RequireSeedTorrentRepository.autoAddToListCronjob]';
        $enabled = Setting::getIsRequireSeedSectionEnabled();
        if (! $enabled) {
            Logger::writeWithContext((string) "{$logPrefix}, not enabled", (string) 'info', (bool) false);

            return;
        }
        $countMaxAllowed = Setting::getRequireSeedSectionTorrentCountMax();
        $countNow = RequireSeedTorrent::query()->count();
        if ($countNow >= $countMaxAllowed) {
            Logger::writeWithContext((string) "{$logPrefix}, max allowed {$countMaxAllowed} reached", (string) 'info', (bool) false);

            return;
        }
        $count = $countMaxAllowed - $countNow;
        $seederMax = Setting::getRequireSeedSectionSeederLte();
        $seederMin = Setting::getRequireSeedSectionSeederGte();
        $logPrefix .= ", countMaxAllowed: $countMaxAllowed, countNow: $countNow, count: $count, seederMax: $seederMax, seederMin: $seederMin";
        $query = Torrent::query()->where('banned', 0)
            ->where('seeders', '<=', $seederMax)
            ->where('seeders', '>=', $seederMin);
        $tags = Setting::getRequireSeedSectionTags();
        if (! empty($tags)) {
            $logPrefix .= ', tags: '.implode(',', array_map(fn (mixed $t): string => self::toStr($t), $tags));
            $query->whereHas('torrent_tags', function ($query) use ($tags) {
                $query->whereIn('tag_id', $tags);
            });
        }
        $list = $query->leftJoin('require_seed_torrents', 'torrents.id', '=', 'require_seed_torrents.torrent_id')
            ->whereNull('require_seed_torrents.id')
            ->orderBy('torrents.seeders', 'asc')
            ->orderBy('torrents.times_completed', 'desc')
            ->orderBy('torrents.hits', 'desc')
            ->limit($count)
            ->get(['torrents.id']);
        $data = [];
        $nowStr = now()->toDateTimeString();
        /** @var \Redis $redis */
        $redis = Redis::connection()->client();
        $cacheKey = $this->getTorrentCacheKey();
        foreach ($list as $item) {
            $data[] = [
                'torrent_id' => $item->id,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
            $redis->hset($cacheKey, self::toStr($item->id ?? null), $nowStr);
        }
        RequireSeedTorrent::query()->insert($data);
        Logger::writeWithContext((string) ("{$logPrefix}, success inserted: ".count($data)), (string) 'info', (bool) false);
    }

    /** @param  Collection<int, mixed>  $torrents */
    public function doRemove(Collection $torrents): void
    {
        $idArr = [];
        /** @var \Redis $redis */
        $redis = Redis::connection()->client();
        $promotionState = Setting::getRequireSeedSectionPromotionState();
        $ttlInSeconds = 24 * 3600;
        foreach ($torrents as $torrent) {
            $torrentId = is_object($torrent) ? self::toInt($torrent->id ?? null) : 0;
            $idArr[] = $torrentId;
            $promotionStateCacheKey = sprintf('%s:%s', Torrent::REQUIRE_SEED_SECTION_PROMOTION_STATE_CACHE_KEY, $torrentId);
            $redis->setex($promotionStateCacheKey, $ttlInSeconds, self::toStr($promotionState));
            // remove torrent from list
            $redis->hDel($this->getTorrentCacheKey(), (string) $torrentId);
            // remove all users under torrent
            $redis->unlink($this->getTorrentUserCacheKey($torrentId));
        }
        RequireSeedTorrent::query()->whereIn('torrent_id', $idArr)->delete();
        UserRequireSeedTorrent::query()->whereIn('torrent_id', $idArr)->delete();
        Logger::writeWithContext((string) ('success removed '.count($idArr)), (string) 'info', (bool) false);
    }

    private function getTorrentCacheKey(): string
    {
        return Torrent::REQUIRE_SEED_SECTION_TORRENT_ON_LIST_CACHE_KEY;
    }

    /** @param  mixed  $torrentId */
    private function getTorrentUserCacheKey($torrentId): string
    {
        return sprintf('%s:%s', Torrent::REQUIRE_SEED_SECTION_TORRENT_USER_CACHE_KEY, self::toInt($torrentId));
    }

    /**
     * @param  mixed  $userId
     * @param  mixed  $torrentId
     */
    public function shouldRecordUser(\Redis $redis, $userId, $torrentId): bool
    {
        $userId = self::toInt($userId);
        $torrentId = self::toInt($torrentId);
        $logPrefix = "userId: $userId, torrentId: $torrentId";
        // check enabled or not
        if (! Setting::getIsRequireSeedSectionEnabled()) {
            Logger::writeWithContext((string) "{$logPrefix}, not enabled", (string) 'debug', (bool) false);

            return false;
        }
        // first, torrent on list
        $onListCacheKey = $this->getTorrentCacheKey();
        if (! $redis->hExists($onListCacheKey, (string) $torrentId)) {
            Logger::writeWithContext((string) "{$logPrefix}, torrent not on list: {$onListCacheKey}", (string) 'debug', (bool) false);

            return false;
        }
        // second, torrent user not exists
        $torrentUserCacheKey = $this->getTorrentUserCacheKey($torrentId);
        if ($redis->hExists($torrentUserCacheKey, (string) $userId)) {
            Logger::writeWithContext((string) "{$logPrefix}, user already exists: {$torrentUserCacheKey}", (string) 'debug', (bool) false);

            return false;
        }

        return true;
    }

    /**
     * @param  mixed  $userId
     * @param  mixed  $torrentId
     * @param  array<int|string, mixed>  $snatchedInfo
     */
    public function recordUser(\Redis $redis, $userId, $torrentId, array $snatchedInfo): void
    {
        $userId = self::toInt($userId);
        $torrentId = self::toInt($torrentId);
        $torrentUserCacheKey = $this->getTorrentUserCacheKey($torrentId);
        $nowStr = now()->toDateTimeString();
        $values = [
            'user_id' => $userId,
            'torrent_id' => $torrentId,
            'seed_time_begin' => self::toInt($snatchedInfo['seedtime'] ?? null),
            'uploaded_begin' => self::toInt($snatchedInfo['uploaded'] ?? null),
            'created_at' => $nowStr,
        ];
        $uniqueBy = ['user_id', 'torrent_id'];
        $update = ['updated_at'];
        UserRequireSeedTorrent::query()->upsert($values, $uniqueBy, $update);
        $redis->hset($torrentUserCacheKey, (string) $userId, $nowStr);
        Logger::writeWithContext((string) "success insert user: {$userId}, torrent: {$torrentId}", (string) 'info', (bool) false);
    }
}
