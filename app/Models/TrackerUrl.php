<?php

declare(strict_types=1);

/**
 * @property int $id
 * @property string $url
 * @property int $enabled
 * @property int $is_default
 * @property int $priority
 * @property string|null $created_at
 * @property string|null $updated_at
 */

namespace App\Models;

use App\Models\Traits\NexusActivityLogTrait;
use App\Support\Logger;
use App\Support\RedisGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Redis;

class TrackerUrl extends NexusModel
{
    use NexusActivityLogTrait;

    /** @var list<string> */
    protected $fillable = ['url', 'enabled', 'is_default', 'priority'];

    /** @var bool */
    public $timestamps = true;

    const TRACKER_URL_CACHE_KEY = 'TRACKER_URL';

    const TRACKER_URL_DEFAULT_CACHE_KEY = 'TRACKER_URL_DEFAULT';

    protected static function booted(): void
    {
        static::saved(function (TrackerUrl $model) {
            if ($model->is_default == 1) {
                self::query()->where('id', '!=', $model->id)->update(['is_default' => 0]);
            }
            self::saveUrlCache();
        });
        static::deleted(static fn () => self::saveUrlCache());
        static::saving(function (TrackerUrl $model) {
            if ($model->is_default == 1) {
                $model->enabled = 1;
            }
        });
    }

    public static function saveUrlCache(): void
    {
        // 添加 id 与 URL 映射 — best-effort: skip when Redis is down.
        /** @var \Redis|null $redis */
        $redis = RedisGuard::attempt(static fn () => Redis::connection()->client());
        if ($redis === null) {
            return;
        }
        $redis->unlink(self::TRACKER_URL_CACHE_KEY, self::TRACKER_URL_DEFAULT_CACHE_KEY);
        $list = self::listAll();
        $first = $list->first();
        $hasDefault = false;
        foreach ($list as $item) {
            $redis->hset(self::TRACKER_URL_CACHE_KEY, $item->id, $item->url);
            if ($item->is_default == 1) {
                $hasDefault = true;
                $redis->set(self::TRACKER_URL_DEFAULT_CACHE_KEY, $item->url);
            }
        }
        if (! $hasDefault && $first) {
            $redis->set(self::TRACKER_URL_DEFAULT_CACHE_KEY, $first->url);
        }
    }

    /** @return  Collection<int, TrackerUrl> */
    public static function listAll()
    {
        return self::query()
            ->where('enabled', 1)
            ->orderBy('is_default', 'desc')
            ->orderBy('priority', 'desc')
            ->get();
    }

    /**
     * @return mixed
     */
    public static function getById(int $trackerUrlId)
    {
        /** @var \Redis|null $redis */
        $redis = RedisGuard::attempt(static fn () => Redis::connection()->client());
        if ($redis === null) {
            // Redis down — read straight from the table. listAll() is ordered
            // by is_default first, matching the cached default semantics.
            $list = self::listAll();
            $row = $trackerUrlId == 0
                ? $list->first()
                : ($list->firstWhere('id', $trackerUrlId) ?? $list->first());

            return $row->url ?? false;
        }
        $notFoundFlagKey = "TRACKER_URL_NOT_FOUND:$trackerUrlId";
        if ($trackerUrlId == 0) {
            return self::getFromRedisWithRetry($redis, 'get', [self::TRACKER_URL_DEFAULT_CACHE_KEY], $notFoundFlagKey);
        }
        $result = self::getFromRedisWithRetry($redis, 'hGet', [self::TRACKER_URL_CACHE_KEY, (string) $trackerUrlId], $notFoundFlagKey);
        if ($result !== false) {
            return $result;
        }
        Logger::writeWithContext((string) "No tracker url found for {$trackerUrlId}, try default", (string) 'warning', (bool) false);

        return self::getFromRedisWithRetry($redis, 'get', [self::TRACKER_URL_DEFAULT_CACHE_KEY], $notFoundFlagKey);
    }

    /**
     * @param  array<int|string, mixed>  $params
     * @return mixed
     */
    private static function getFromRedisWithRetry(\Redis $redis, string $command, array $params, string $notFoundFlagKey)
    {
        /** @var callable $callable */
        $callable = [$redis, $command];
        $result = $callable(...$params);
        if ($result !== false) {
            return $result;
        }
        // 有不存在标记，不要再尝试，直接返回 false
        if ($redis->exists($notFoundFlagKey)) {
            return false;
        }
        $lockKey = "$notFoundFlagKey:lock";
        if (! $redis->set($lockKey, 1, ['nx', 'ex' => 5])) {
            return false;
        }
        try {
            self::saveUrlCache();
            /** @var callable $callable */
            $callable = [$redis, $command];
            $result = $callable(...$params);
            if ($result !== false) {
                return $result;
            }
            // 只从 db 拉取一次，仍然没有即标记不存在, 有效期 15 分钟
            $redis->setex($notFoundFlagKey, 900, date('Y-m-d H:i:s'));
        } catch (\Throwable $throwable) {
            Logger::writeWithContext((string) $throwable->getMessage(), (string) 'error', (bool) false);
        } finally {
            $redis->del($lockKey);
        }
        Logger::writeWithContext((string) sprintf('redis command %s with args %s no result', $command, json_encode($params)), (string) 'error', (bool) false);

        return false;
    }
}
