<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Repositories\AnnounceUserRepository;
use App\Support\RedisGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

/**
 * Shared passkey → tracker-user lookup for announce/scrape.
 *
 * Negative results are never cached: caching an empty row would poison a
 * valid passkey for the full TTL whenever the DB lookup ran during a
 * transient window (fresh seed, replication lag, mid-deploy). A cached
 * empty array is treated as a miss and self-heals on the next request.
 */
final class PasskeyUserLookup
{
    public function __construct(private readonly AnnounceUserRepository $announceUserRepository) {}

    private const CACHE_TTL = 3600;

    /**
     * Cache-key suffix for the invalid-passkey marker. Hashed so a
     * caller-controlled passkey cannot mint arbitrary Redis keys.
     */
    public static function invalidKey(string $passkey): string
    {
        return 'passkey_invalid:'.hash('sha256', $passkey);
    }

    /**
     * Passkey-keyed cache entry. Hashed so passkeys never appear in
     * Redis key names (keyspace is visible to monitoring/CLI access).
     */
    public static function userCacheKey(string $passkey, string $suffix): string
    {
        return 'user_passkey_'.hash('sha256', $passkey).'_'.$suffix;
    }

    /**
     * @return array<string, mixed> empty array when the passkey is unknown
     */
    public function find(string $passkey): array
    {
        $cacheKey = self::userCacheKey($passkey, 'content');
        $cached = RedisGuard::attempt(static fn () => Cache::get($cacheKey));

        if (is_array($cached) && $cached !== []) {
            /** @var array<string, mixed> $cached */
            return $cached;
        }

        $user = $this->query($passkey);
        if ($user !== []) {
            RedisGuard::attempt(static function () use ($cacheKey, $user, $passkey) {
                Cache::put($cacheKey, $user, self::CACHE_TTL);
                /** @var \Redis|\RedisCluster $redisClient */
                $redisClient = Redis::connection()->client();
                $redisClient->del(self::invalidKey($passkey));
            });
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @return array<string, mixed>
     */
    private function query(string $passkey): array
    {
        $user = $this->announceUserRepository->findByPasskey($passkey, [
            'id', 'username', 'downloadpos', 'enabled', 'uploaded', 'downloaded',
            'class', 'parked', 'clientselect', 'showclienterror', 'passkey',
            'donor', 'donoruntil', 'seedbonus', 'tracker_url_id',
        ]);

        return $user ? $user->toArray() : [];
    }
}
