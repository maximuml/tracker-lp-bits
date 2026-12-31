<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\ModelEvent;
use App\Models\Snatch;
use App\Models\TorrentBuyLog;
use App\Support\Logger;
use App\Support\ModelEventPublisher;
use App\Support\RedisGuard;
use Illuminate\Support\Facades\Redis;

/**
 * Handles paid-torrent purchase state and Redis cache logic.
 *
 * Extracted from TorrentRepository to reduce god-object surface area.
 */
class TorrentPurchaseRepository extends BaseRepository
{
    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    public const BOUGHT_USER_CACHE_KEY_PREFIX = 'torrent_purchasers';

    public const BUY_FAIL_CACHE_KEY_PREFIX = 'torrent_purchase_fails';

    public const BUY_STATUS_SUCCESS = 0;

    public const BUY_STATUS_NOT_YET = -1;

    public const BUY_STATUS_UNKNOWN = -2;

    /** @param  mixed  $torrentId */
    public function loadBoughtUser($torrentId): int
    {
        $torrentId = self::toInt($torrentId);
        $size = 500;
        $page = 1;
        /** @var \Redis $redis */
        $redis = Redis::connection()->client();
        $total = 0;
        while (true) {
            // Deep-audit №7: paging without ORDER BY lets MySQL return rows in
            // arbitrary physical order — rows inserted mid-scan can shift
            // entries across page boundaries and buyers get skipped.
            $list = TorrentBuyLog::query()->where('torrent_id', $torrentId)->orderBy('id')->forPage($page, $size)->get(['torrent_id', 'uid']);
            if ($list->isEmpty()) {
                break;
            }
            foreach ($list as $item) {
                $key = $this->getBoughtUserCacheKey($torrentId, $item->uid);
                $redis->set($key, 1, ['EX' => 86400 * 30]);
                $total += 1;
                Logger::writeWithContext((string) sprintf('set %s 1', $key), (string) 'info', (bool) false);
            }
            $page++;
        }
        Logger::writeWithContext((string) "torrent_purchasers:{$torrentId} LOAD DONE, total: {$total}", (string) 'info', (bool) false);

        return $total;
    }

    /**
     * @param  mixed  $uid
     * @param  mixed  $torrentId
     * @param  mixed  $buyLogId
     *
     * @throws \RedisException
     */
    public function addBuySuccessCache($uid, $torrentId, $buyLogId): void
    {
        $uid = self::toInt($uid);
        $torrentId = self::toInt($torrentId);
        $buyLogId = self::toInt($buyLogId);
        RedisGuard::attempt(function () use ($torrentId, $uid) {
            /** @var \Redis $client */
            $client = Redis::connection()->client();

            return $client->set($this->getBoughtUserCacheKey($torrentId, $uid), 1, ['NX', 'EX' => 86400 * 30]);
        });
        $record = Snatch::query()
            ->where('torrentid', $torrentId)
            ->where('userid', $uid)
            ->first();
        if ($record) {
            $record->buy_log_id = $buyLogId;
            $record->save();
            ModelEventPublisher::publish(ModelEvent::SnatchedUpdated, $record->id, '');
        } else {
            Logger::writeWithContext((string) "addBuySuccessCache, uid: {$uid}, torrentId: {$torrentId}, buyLogId: {$buyLogId}, snatched not exists", (string) 'error', (bool) false);
        }

    }

    /**
     * @param  mixed  $uid
     * @param  mixed  $torrentId
     */
    public function hasBuySuccessCache($uid, $torrentId): bool
    {
        $key = $this->getBoughtUserCacheKey($torrentId, $uid);
        $exists = RedisGuard::attempt(static function () use ($key) {
            /** @var \Redis $client */
            $client = Redis::connection()->client();

            return $client->exists($key);
        });
        if ($exists) {
            return true;
        }

        return false;
    }

    /**
     * @param  mixed  $uid
     * @param  mixed  $torrentId
     */
    public function hasBuySuccess($uid, $torrentId): bool
    {
        if ($this->hasBuySuccessCache($uid, $torrentId)) {
            return true;
        }
        $buyLog = TorrentBuyLog::query()
            ->where('torrent_id', $torrentId)
            ->where('uid', $uid)
            ->first();
        if ($buyLog) {
            $this->addBuySuccessCache($uid, $torrentId, $buyLog->id);
        }

        return $buyLog != null;
    }

    /**
     * @param  mixed  $uid
     * @param  mixed  $torrentId
     */
    public function getBuyStatus($uid, $torrentId): int
    {
        if ($this->hasBuySuccess($uid, $torrentId)) {
            return self::BUY_STATUS_SUCCESS;
        }
        $buyFailCount = $this->getBuyFailCache($uid, $torrentId);
        if ($buyFailCount > 0) {
            return $buyFailCount;
        }

        return self::BUY_STATUS_UNKNOWN;
    }

    /**
     * @param  mixed  $uid
     * @param  mixed  $torrentId
     *
     * @throws \RedisException
     */
    public function addBuyFailCache($uid, $torrentId): void
    {
        $key = $this->getBuyFailCacheKey(self::toInt($uid), self::toInt($torrentId));
        $result = RedisGuard::attempt(static function () use ($key) {
            /** @var \Redis $client */
            $client = Redis::connection()->client();

            return $client->incr($key);
        });
        if ($result == 1) {
            RedisGuard::attempt(static function () use ($key) {
                /** @var \Redis $client */
                $client = Redis::connection()->client();

                return $client->expire($key, 3600);
            });
        }
    }

    /**
     * @param  mixed  $uid
     * @param  mixed  $torrentId
     *
     * @throws \RedisException
     */
    public function getBuyFailCache($uid, $torrentId): int
    {
        $failKey = $this->getBuyFailCacheKey(self::toInt($uid), self::toInt($torrentId));
        $count = RedisGuard::attempt(
            static function () use ($failKey) {
                /** @var \Redis $client */
                $client = Redis::connection()->client();

                return $client->get($failKey);
            },
            0,
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @param  mixed  $torrentId
     * @param  mixed  $userId
     */
    public function getBoughtUserCacheKey($torrentId, $userId): string
    {
        return sprintf('%s:%s:%s', self::BOUGHT_USER_CACHE_KEY_PREFIX, self::toInt($torrentId), self::toInt($userId));
    }

    public function getBuyFailCacheKey(int $userId, int $torrentId): string
    {
        return sprintf('%s:%s:%s', self::BUY_FAIL_CACHE_KEY_PREFIX, $userId, $torrentId);
    }

    /**
     * Id of the buy row if the user already owns the torrent — the job
     * replays it to mark the success cache.
     */
    public function findBuyLogId(int $uid, int $torrentId): ?int
    {
        $buyLog = TorrentBuyLog::query()
            ->where('uid', $uid)
            ->where('torrent_id', $torrentId)
            ->first();

        return $buyLog === null ? null : (int) $buyLog->id;
    }
}
