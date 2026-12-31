<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\TorrentDownloadRepositoryInterface;
use App\Exceptions\NexusException;
use App\Models\Torrent;
use App\Models\TorrentSecret;
use App\Models\User;
use App\Support\Config\SiteConfig;
use App\Support\Env;
use App\Support\Logger;
use App\Support\RedisGuard;
use App\Support\State\TorrentDownloadState;
use App\Support\Url;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Hashids\Hashids;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Rhilip\Bencode\Bencode;

/**
 * Handles download URL/hashing, tracker report auth keys, and pieces-hash cache.
 *
 * Extracted from TorrentRepository to reduce god-object surface area.
 */
class TorrentDownloadRepository extends BaseRepository implements TorrentDownloadRepositoryInterface
{
    public const PIECES_HASH_CACHE_KEY = 'torrent_pieces_hash';

    /**
     * @param  mixed  $id
     * @param  array<int|string, mixed>|User  $user
     */
    public function getDownloadUrl($id, array|User $user): string
    {
        $uid = is_array($user) ? ($user['id'] ?? null) : $user->id;

        return sprintf(
            '%s/download?downhash=%s.%s',
            Url::schemeAndHost(false), is_scalar($uid) ? (string) $uid : '', $this->encryptDownHash($id, $user)
        );
    }

    /**
     * @param  mixed  $id
     * @param  mixed  $user
     */
    public function encryptDownHash($id, $user): string
    {
        $userInfo = $this->getUserForDownHash($user);
        $key = $this->getHkdfDownHashKey($userInfo['id'], $userInfo['passkey']);
        $payload = [
            'id' => $id,
            'exp' => time() + 3600,
        ];

        return JWT::encode($payload, $key, 'HS256');
    }

    /**
     * @param  mixed  $downHash
     * @param  mixed  $user
     * @return array<int|string, mixed>
     */
    public function decryptDownHash($downHash, $user)
    {
        $downHash = is_string($downHash) ? $downHash : '';
        $userInfo = $this->getUserForDownHash($user);
        $keys = $this->buildDownHashVerificationKeys($userInfo['id'], $userInfo['passkey']);

        foreach ($keys as $key) {
            try {
                $decoded = JWT::decode($downHash, new Key($key, 'HS256'));

                return [$decoded->id];
            } catch (\Exception $e) {
                continue;
            }
        }

        Logger::write("Invalid down hash: $downHash", 'error');

        return [];
    }

    /**
     * @param  mixed  $user
     * @return array{id: int, passkey: string}
     */
    private function getUserForDownHash($user): array
    {
        $passkey = '';
        if ($user instanceof User && $user->passkey) {
            $passkey = $user->passkey;
            $id = (int) $user->id;
        } elseif (is_array($user) && ! empty($user['passkey'])) {
            $rawPasskey = $user['passkey'];
            $passkey = is_scalar($rawPasskey) ? (string) $rawPasskey : '';
            $rawId = $user['id'] ?? 0;
            $id = is_numeric($rawId) ? (int) $rawId : 0;
        } elseif (is_scalar($user)) {
            $user = User::query()->findOrFail(intval($user), ['id', 'passkey']);
            $passkey = $user->passkey;
            $id = (int) $user->id;
        } else {
            throw new \InvalidArgumentException('Invalid user: '.json_encode($user));
        }

        if (empty($passkey)) {
            throw new \InvalidArgumentException('Invalid user: '.json_encode($user));
        }

        return ['id' => $id, 'passkey' => $passkey];
    }

    /**
     * @return array<int, string>
     */
    private function buildDownHashVerificationKeys(int $userId, string $passkey): array
    {
        $keys = [$this->getHkdfDownHashKey($userId, $passkey)];

        // Legacy md5-based keys are still accepted until the user changes their
        // passkey; the old key material includes the passkey, so a passkey
        // rotation automatically invalidates any previously issued md5 downhash.
        // ALLOW_LEGACY_DOWNHASH=false drops the fallback entirely — read via
        // Env (not config()) so pure-unit callers without the container work.
        if (filter_var(Env::get('ALLOW_LEGACY_DOWNHASH', true), FILTER_VALIDATE_BOOLEAN)) {
            $now = time();
            foreach ([$now, $now - 86400, $now - 2 * 86400] as $ts) {
                $keys[] = $this->getLegacyMd5DownHashKey($userId, $passkey, date('Ymd', $ts));
            }
        }

        return $keys;
    }

    private function getHkdfDownHashKey(int $userId, string $passkey): string
    {
        $cacheKey = $userId.':'.$passkey;
        if (isset(TorrentDownloadState::instance()->downHashKeys[$cacheKey])) {
            return TorrentDownloadState::instance()->downHashKeys[$cacheKey];
        }

        $appKeyEnv = Env::get('APP_KEY', '');
        $appKey = is_string($appKeyEnv) ? $appKeyEnv : '';
        if ($appKey === '') {
            throw new \RuntimeException('APP_KEY is not configured for downhash');
        }

        if (str_starts_with($appKey, 'base64:')) {
            $appKey = base64_decode(substr($appKey, 7));
        }

        return TorrentDownloadState::instance()->downHashKeys[$cacheKey] = hash_hkdf('sha256', $appKey, 32, 'nexus-downhash-'.$userId.'-'.$passkey);
    }

    private function getLegacyMd5DownHashKey(int $userId, string $passkey, string $dateYmd): string
    {
        return md5($passkey.$dateYmd.$userId);
    }

    /**
     * @param  mixed  $authKey
     * @return array<int|string, mixed>
     *
     * @deprecated
     *
     * @throws NexusException
     */
    public function checkTrackerReportAuthKey($authKey)
    {
        $arr = explode('|', is_string($authKey) ? $authKey : '');
        if (count($arr) != 3) {
            throw new NexusException('Invalid authkey');
        }
        $id = $arr[0];
        $uid = $arr[1];
        $hash = $arr[2];
        $key = $this->getTrackerReportAuthKeySecret($id, $uid);

        return (new Hashids($key))->decode($hash);
    }

    /**
     * @param  mixed  $id
     * @param  mixed  $uid
     * @param  mixed  $initializeIfNotExists
     */
    private function getTrackerReportAuthKeySecret($id, $uid, $initializeIfNotExists = false): string
    {
        $id = is_scalar($id) ? (string) $id : '';
        $uid = is_scalar($uid) ? (string) $uid : '';
        $secret = Cache::remember("torrent_secret_{$uid}_{$id}", 3600, function () use ($id, $uid) {
            return TorrentSecret::query()
                ->where('uid', $uid)
                ->where(fn ($query) => $query->whereNull('torrent_id')->orWhere('torrent_id', $id))
                ->orderBy('torrent_id', 'desc')
                ->orderBy('id', 'desc')
                ->first() ?? false;
        });

        if ($secret) {
            return $secret->secret;
        }
        if ($initializeIfNotExists) {
            $insert = [
                'uid' => $uid,
                'torrent_id' => null,
                'secret' => Str::random(),
            ];
            Logger::writeWithContext((string) ('[INSERT_TORRENT_SECRET] uid='.$uid.' torrent_id='.$id), (string) 'info', (bool) false);
            TorrentSecret::query()->insert($insert);

            return $insert['secret'];
        }
        throw new NexusException('No valid report secret, please re-download this torrent.');
    }

    /**
     * @param  mixed  $uid
     * @param  mixed  $torrentId
     */
    public function resetTrackerReportAuthKeySecret($uid, $torrentId = 0): string
    {
        $insert = [
            'uid' => $uid,
            'secret' => Str::random(),
            'torrent_id' => $torrentId > 0 ? $torrentId : null,
        ];
        if ($torrentId > 0) {
            TorrentSecret::query()->insert($insert);

            return $insert['secret'];
        }

        DB::transaction(function () use ($uid, $insert) {
            TorrentSecret::query()->where('uid', $uid)->delete();
            TorrentSecret::query()->insert($insert);
        });

        return $insert['secret'];

    }

    public function addPiecesHashCache(int $torrentId, string $piecesHash): bool|int|\Redis
    {
        $value = $this->buildPiecesHashCacheValue($torrentId, $piecesHash);

        /** @var \Redis $client */
        $client = Redis::connection()->client();

        return RedisGuard::attempt(
            static fn () => $client->hSet(self::PIECES_HASH_CACHE_KEY, $piecesHash, $value),
            false
        );
    }

    private function buildPiecesHashCacheValue(int $torrentId, string $piecesHash): bool|string
    {
        return json_encode(['torrent_id' => $torrentId, 'pieces_hash' => $piecesHash]);
    }

    public function delPiecesHashCache(string $piecesHash): bool|int|\Redis
    {
        /** @var \Redis $client */
        $client = Redis::connection()->client();

        return RedisGuard::attempt(
            static fn () => $client->hDel(self::PIECES_HASH_CACHE_KEY, $piecesHash),
            false
        );
    }

    /**
     * @param  mixed  $piecesHash
     * @return array<int|string, mixed>
     */
    public function getPiecesHashCache($piecesHash): array
    {
        if (! is_array($piecesHash)) {
            $piecesHash = [$piecesHash];
        }
        $maxCount = 100;
        if (count($piecesHash) > $maxCount) {
            throw new \InvalidArgumentException("too many pieces hash, must less then $maxCount");
        }
        /** @var \Redis $client */
        $client = Redis::connection()->client();
        /** @var array<int, mixed> $results */
        $results = RedisGuard::attempt(static function () use ($piecesHash, $client) {
            $pipe = $client->multi(\Redis::PIPELINE);
            foreach ($piecesHash as $hash) {
                $pipe->hGet(self::PIECES_HASH_CACHE_KEY, is_scalar($hash) ? (string) $hash : '');
            }

            return $pipe->exec();
        }, []);
        $logPrefix = sprintf('piecesHashCount: %s, resultCount: %s', count($piecesHash), count($results));
        $out = [];
        foreach ($results as $item) {
            if (! is_string($item)) {
                continue;
            }
            $arr = json_decode($item, true);
            if (is_array($arr) && isset($arr['torrent_id'], $arr['pieces_hash']) && (is_string($arr['pieces_hash']) || is_int($arr['pieces_hash']))) {
                $out[$arr['pieces_hash']] = $arr['torrent_id'];
            } else {
                Logger::writeWithContext((string) sprintf('%s, invalid item: %s(%s)', $logPrefix, var_export($item, true), gettype($item)), (string) 'info', (bool) false);
            }
        }

        return $out;
    }

    /**
     * @param  mixed  $id
     * @return array<int|string, mixed>
     */
    public function loadPiecesHashCache($id = 0): array
    {
        $page = 1;
        $size = 1000;
        $query = Torrent::query();
        if ($id) {
            $query = $query->whereIn('id', Arr::wrap($id));
        }
        $total = $success = 0;
        $torrentDir = sprintf(
            '%s/%s/',
            rtrim(ROOT_PATH, '/'),
            rtrim(SiteConfig::current()->main->torrentDir(), '/')
        );
        while (true) {
            $list = (clone $query)->forPage($page, $size)->get(['id', 'pieces_hash']);
            if ($list->isEmpty()) {
                Logger::writeWithContext((string) "page: {$page}, size: {$size}, no more data...", (string) 'info', (bool) false);
                break;
            }
            /** @var \Redis $pipeClient */
            $pipeClient = Redis::connection()->client();
            $pipe = $pipeClient->multi(\Redis::PIPELINE);
            $piecesHashRows = [];
            $currentCount = 0;
            foreach ($list as $item) {
                $total++;
                try {
                    $piecesHash = $item->pieces_hash;
                    if (! $piecesHash) {
                        $torrentFile = $torrentDir.$item->id.'.torrent';
                        $loadResult = Bencode::load($torrentFile);
                        $info = is_array($loadResult) && is_array($loadResult['info'] ?? null) ? $loadResult['info'] : [];
                        $piecesRaw = $info['pieces'] ?? '';
                        $piecesHash = sha1(is_string($piecesRaw) ? $piecesRaw : '');
                        $piecesHashRows[] = [
                            'id' => (int) $item->id,
                            'pieces_hash' => $piecesHash,
                        ];
                        Logger::writeWithContext((string) sprintf('torrent: %s no pieces hash, load from torrent file: %s, pieces hash: %s', $item->id, $torrentFile, $piecesHash), (string) 'info', (bool) false);
                    }
                    $pipe->hSet(self::PIECES_HASH_CACHE_KEY, $piecesHash, $this->buildPiecesHashCacheValue($item->id, $piecesHash));
                    $success++;
                    $currentCount++;
                } catch (\Exception $exception) {
                    Logger::writeWithContext((string) sprintf('load pieces hash of torrent: %s error: %s', $item->id, $exception->getMessage()), (string) 'error', (bool) false);
                }
            }
            $pipe->exec();
            if (! empty($piecesHashRows)) {
                DB::table('torrents')->upsert($piecesHashRows, ['id'], ['pieces_hash']);
            }
            Logger::writeWithContext((string) "success load page: {$page}, size: {$size}, count: {$currentCount}", (string) 'info', (bool) false);
            $page++;
        }
        Logger::writeWithContext((string) "[DONE], total: {$total}, success: {$success}", (string) 'info', (bool) false);

        return compact('total', 'success');
    }

    public function touchCacheStamp(int|string $torrentId, string $field = 'cache_stamp'): void
    {
        DB::table('torrents')
            ->where('id', $torrentId)
            ->update([$field => time()]);
    }

    public function resetCacheStamp(int|string $torrentId, string $field = 'cache_stamp'): void
    {
        DB::table('torrents')
            ->where('id', $torrentId)
            ->update([$field => 0]);
    }
}
