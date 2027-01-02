<?php

declare(strict_types=1);

namespace App\Services\Announce;

use App\Contracts\PeerLimitGuardInterface;
use App\DTOs\Announce\AnnounceUser;
use App\DTOs\AnnounceRequestDto;
use App\Exceptions\TrackerException;
use App\Models\Peer;
use App\Models\Snatch;
use App\Services\TorrentStatsService;
use App\Support\Cast;
use App\Support\Logger;
use Illuminate\Support\Facades\DB;

final class PeerLifecycle
{
    private AnnounceUser $user;

    private string $dt;

    /** @var array{port: int|string, uploaded: int|string, downloaded: int|string, passkey: int|string, ...} */
    private array $params;

    private string $peerId = '';

    private string $ip = '';

    private ?string $ipv4 = null;

    private ?string $ipv6 = null;

    private string $agent = '';

    private int $seeder = 0;

    private ?string $event = null;

    private int $left = 0;

    private int $userId = 0;

    private int $torrentId = 0;

    /** @var array{last_action: string|null, prev_action: string|null, uploaded: int|string, downloaded: int|string, id: int|string, seeder: int|string, ...}|null */
    private ?array $self = null;

    /** @var array{finished: int|string, id: int|string, ...}|false */
    private array|false $snatchInfo = false;

    /** @var array<string, mixed> */
    private array $torrentUpdate = [];

    private readonly PeerLimitGuardInterface $limitGuard;

    private readonly TorrentStatsService $torrentStats;

    /**
     * @param  array<string, mixed>  $torrent
     */
    public function __construct(AnnounceRequestDto $dto, array $torrent, AnnounceUser $user, string $dt, TorrentStatsService $torrentStats, PeerLimitGuardInterface $limitGuard)
    {
        $this->limitGuard = $limitGuard;
        $this->torrentStats = $torrentStats;
        $this->user = $user;
        $this->dt = $dt;

        /** @var array{port: int|string, uploaded: int|string, downloaded: int|string, passkey: int|string, ...} $params */
        $params = $dto->toParams();
        $this->params = $params;
        $this->peerId = $dto->peerId->toBinary();
        $this->ip = $dto->ip;
        $this->ipv4 = $dto->ipv4;
        $this->ipv6 = $dto->ipv6;
        $this->agent = $dto->userAgent;
        $this->seeder = $dto->isSeeder() ? 1 : 0;
        $this->left = $dto->left;
        $this->event = $dto->event;
        $this->userId = $user->id;
        $this->torrentId = Cast::toInt($torrent['id'] ?? null);
    }

    /**
     * @param  array<string, mixed>|false  $snatchInfo
     */
    public function setSnatchInfo(array|false $snatchInfo): void
    {
        /** @var array{finished: int|string, id: int|string, ...}|false $snatchInfo */
        $this->snatchInfo = $snatchInfo;
    }

    public function process(int $upthis, int $downthis, ?string $snatchTimeColumn, int $snatchTimeIncrement, int $leechTimeNoSeederIncrement): PeerLifecycleResult
    {
        if ($this->self !== null && $this->event === 'stopped') {
            $this->processStopped($upthis, $downthis, (string) $snatchTimeColumn, $snatchTimeIncrement, $leechTimeNoSeederIncrement);
        } elseif ($this->self !== null) {
            $this->processUpdate($upthis, $downthis, (string) $snatchTimeColumn, $snatchTimeIncrement, $leechTimeNoSeederIncrement);
        } else {
            $this->processNewPeer();
        }

        return new PeerLifecycleResult($this->torrentUpdate, $this->snatchInfo, $this->self);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findSelf(): ?array
    {
        $selfRecord = Peer::query()
            ->where('torrent', $this->torrentId)
            ->where('userid', $this->userId)
            ->where('peer_id', $this->peerId)
            ->toBase()
            ->first();

        if (! $selfRecord) {
            return null;
        }

        /** @var array<string, mixed> $selfRow */
        $selfRow = (array) $selfRecord;
        $this->applySelfRow($selfRow);

        return $this->self;
    }

    /**
     * Replace the cached peer row with the row read under the announce
     * transaction's row lock, so uploaded/downloaded deltas are computed
     * against the serialized value rather than a pre-lock snapshot. A
     * null row means the peer disappeared between findSelf() and the
     * lock — the lifecycle then takes the new-peer path.
     *
     * @param  array<string, mixed>|null  $row
     */
    public function applyLockedSelf(?array $row): void
    {
        if ($row === null) {
            $this->self = null;

            return;
        }

        $this->applySelfRow($row);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function applySelfRow(array $row): void
    {
        /** @var array{last_action: string|null, prev_action: string|null, uploaded: int|string, downloaded: int|string, id: int|string, seeder: int|string, ...} $row */
        $this->self = $row;
        $this->self['last_action_unix_timestamp'] = $this->self['last_action']
            ? strtotime($this->self['last_action'])
            : 0;
        $this->self['announcetime'] = max(0, TIMENOW - (int) $this->self['last_action_unix_timestamp']);
        $this->self['prevts'] = ! empty($this->self['prev_action'])
            ? strtotime($this->self['prev_action'])
            : 0;
    }

    private function processNewPeer(): void
    {
        if ($this->event === 'stopped') {
            Logger::writeWithContext((string) "[INSERT PEER] event = 'stopped', ignore.", (string) 'info', (bool) false);

            return;
        }

        $isPeerExist = Peer::query()
            ->where('torrent', $this->torrentId)
            ->where('peer_id', $this->peerId)
            ->where('userid', $this->userId)
            ->exists();

        if ($isPeerExist) {
            Logger::writeWithContext((string) "[INSERT PEER] peer already exists for torrent: {$this->torrentId}, user: {$this->userId}.", (string) 'info', (bool) false);

            return;
        }

        $sameIPRecord = Peer::query()
            ->where('torrent', $this->torrentId)
            ->where('userid', $this->userId)
            ->where('ip', $this->ip)
            ->value('id');
        if (! empty($sameIPRecord) && $this->seeder === 1) {
            $this->limitGuard->warn('You cannot seed the same torrent in the same location from more than 1 client.', 300);
        }

        $valid = Peer::query()
            ->where('torrent', $this->torrentId)
            ->where('userid', $this->userId)
            ->count();
        if ($valid >= 1 && $this->seeder === 0) {
            throw TrackerException::failure('You already are downloading the same torrent. You may only leech from one location at a time.');
        }
        if ($valid >= 3 && $this->seeder === 1) {
            throw TrackerException::failure('You cannot seed the same torrent from more than 3 locations.');
        }

        $this->limitGuard->enforceForNewPeer($this->user);

        $peerInsert = [
            'torrent' => $this->torrentId,
            'userid' => $this->userId,
            'peer_id' => $this->peerId,
            'ip' => $this->ip,
            'port' => (int) $this->params['port'],
            'connectable' => 1,
            'uploaded' => (int) $this->params['uploaded'],
            'downloaded' => (int) $this->params['downloaded'],
            'to_go' => $this->left,
            'started' => $this->dt,
            'last_action' => $this->dt,
            'seeder' => $this->seeder,
            'agent' => $this->agent,
            'downloadoffset' => (int) $this->params['downloaded'],
            'uploadoffset' => (int) $this->params['uploaded'],
            'passkey' => $this->params['passkey'],
        ];

        if ($this->ipv4) {
            $peerInsert['ipv4'] = $this->ipv4;
        }
        if ($this->ipv6) {
            $peerInsert['ipv6'] = $this->ipv6;
        }

        Logger::writeWithContext((string) ("[INSERT PEER] peer not exists for torrent: {$this->torrentId}, user: {$this->userId}, peer_id: ".bin2hex($this->peerId)), (string) 'info', (bool) false);

        try {
            Peer::query()->insert($peerInsert);
            $this->torrentUpdate[$this->seeder === 1 ? 'seeders' : 'leechers'] = DB::raw(
                $this->seeder === 1 ? 'seeders + 1' : 'leechers + 1'
            );

            $existingSnatchId = Snatch::query()
                ->where('torrentid', $this->torrentId)
                ->where('userid', $this->userId)
                ->value('id');

            if ($existingSnatchId) {
                Snatch::query()->where('id', Cast::toInt($existingSnatchId))->update([
                    'to_go' => $this->left,
                    'last_action' => $this->dt,
                ]);
                /** @var array{finished: int|string, id: int|string, ...}|false $snatchReloaded */
                $snatchReloaded = $this->torrentStats->getSnatchInfo($this->torrentId, $this->userId);
                $this->snatchInfo = $snatchReloaded;
            } else {
                $snatchInsert = [
                    'torrentid' => $this->torrentId,
                    'userid' => $this->userId,
                    'ip' => $this->ip,
                    'port' => (int) $this->params['port'],
                    'uploaded' => (int) $this->params['uploaded'],
                    'downloaded' => (int) $this->params['downloaded'],
                    'to_go' => $this->left,
                    'startdat' => $this->dt,
                    'last_action' => $this->dt,
                ];
                Snatch::query()->insert($snatchInsert);
                /** @var array{finished: int|string, id: int|string, ...}|false $snatchReloaded */
                $snatchReloaded = $this->torrentStats->getSnatchInfo($this->torrentId, $this->userId);
                $this->snatchInfo = $snatchReloaded;
            }
        } catch (\Exception $exception) {
            Logger::writeWithContext((string) ('[INSERT PEER] error: '.$exception->getMessage()), (string) 'info', (bool) false);
        }
    }

    private function processUpdate(int $upthis, int $downthis, string $snatchTimeColumn, int $snatchTimeIncrement, int $leechTimeNoSeederIncrement): void
    {
        $peerIPUpdate = [];
        if ($this->ipv4) {
            $peerIPUpdate['ipv4'] = $this->ipv4;
        }
        if ($this->ipv6) {
            $peerIPUpdate['ipv6'] = $this->ipv6;
        }

        // Client-reported cumulative counters must never move backwards:
        // a regression would re-credit the same bytes on the next delta.
        $reportedUploaded = (int) $this->params['uploaded'];
        $reportedDownloaded = (int) $this->params['downloaded'];
        $storedUploaded = (int) ($this->self['uploaded'] ?? 0);
        $storedDownloaded = (int) ($this->self['downloaded'] ?? 0);
        if ($reportedUploaded < $storedUploaded || $reportedDownloaded < $storedDownloaded) {
            Logger::writeWithContext((string) "[ANNOUNCE] counter regression, torrent: {$this->torrentId}, user: {$this->userId}, uploaded {$storedUploaded} -> {$reportedUploaded}, downloaded {$storedDownloaded} -> {$reportedDownloaded}", (string) 'info');
        }

        $peerUpdate = [
            'ip' => $this->ip,
            'port' => (int) $this->params['port'],
            'uploaded' => max($reportedUploaded, $storedUploaded),
            'downloaded' => max($reportedDownloaded, $storedDownloaded),
            'to_go' => $this->left,
            'prev_action' => (string) ($this->self['last_action'] ?? ''),
            'last_action' => $this->dt,
            'seeder' => $this->seeder,
            'agent' => $this->agent,
        ];

        $snatchUpdate = $this->buildSnatchUpdate($upthis, $downthis, $snatchTimeColumn, $snatchTimeIncrement, $leechTimeNoSeederIncrement);

        if ($this->event === 'completed') {
            $peerUpdate['finishedat'] = TIMENOW;
            $snatchUpdate['completedat'] = $this->dt;
            $snatchUpdate['finished'] = 1;

            // W2-04: Idempotency guard — only increment times_completed if
            // this peer has not already completed this torrent. Without this
            // check, a duplicate/retried "completed" event would double-count.
            $alreadyFinished = is_array($this->snatchInfo)
                && (int) ($this->snatchInfo['finished'] ?? 0) === 1;
            if (! $alreadyFinished) {
                $this->torrentUpdate['times_completed'] = DB::raw('times_completed + 1');
            }
        }

        $peerUpdate = array_merge($peerUpdate, $peerIPUpdate);

        $peerAffected = Peer::query()->where('id', (int) ($this->self['id'] ?? 0))->update($peerUpdate);

        if ($peerAffected > 0) {
            if ($this->seeder !== (int) ($this->self['seeder'] ?? 0)) {
                if ($this->seeder === 1) {
                    $this->torrentUpdate['seeders'] = DB::raw('seeders + 1');
                    $this->torrentUpdate['leechers'] = DB::raw('GREATEST(leechers - 1, 0)');
                } else {
                    $this->torrentUpdate['seeders'] = DB::raw('GREATEST(seeders - 1, 0)');
                    $this->torrentUpdate['leechers'] = DB::raw('leechers + 1');
                }
            }

            if (! empty($this->snatchInfo)) {
                Snatch::query()->where('id', (int) $this->snatchInfo['id'])->update($snatchUpdate);
            }
        }
    }

    private function processStopped(int $upthis, int $downthis, string $snatchTimeColumn, int $snatchTimeIncrement, int $leechTimeNoSeederIncrement): void
    {
        $snatchUpdate = $this->buildSnatchUpdate($upthis, $downthis, $snatchTimeColumn, $snatchTimeIncrement, $leechTimeNoSeederIncrement);

        $deleted = Peer::query()->where('id', (int) ($this->self['id'] ?? 0))->delete();
        if ($deleted) {
            $this->torrentUpdate[((int) ($this->self['seeder'] ?? 0)) === 1 ? 'seeders' : 'leechers'] = DB::raw(
                ((int) ($this->self['seeder'] ?? 0)) === 1 ? 'GREATEST(seeders - 1, 0)' : 'GREATEST(leechers - 1, 0)'
            );

            if (! empty($this->snatchInfo)) {
                Snatch::query()->where('id', (int) $this->snatchInfo['id'])->update($snatchUpdate);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSnatchUpdate(int $upthis, int $downthis, string $snatchTimeColumn, int $snatchTimeIncrement, int $leechTimeNoSeederIncrement): array
    {
        if (! in_array($snatchTimeColumn, ['seedtime', 'leechtime'], true)) {
            throw new \InvalidArgumentException('Invalid snatch time column: '.$snatchTimeColumn);
        }
        $snatchUpdate = [
            'uploaded' => DB::raw(DB::getQueryGrammar()->wrap('uploaded').' + '.(int) $upthis), // @phpstan-ignore argument.type
            'downloaded' => DB::raw(DB::getQueryGrammar()->wrap('downloaded').' + '.(int) $downthis), // @phpstan-ignore argument.type
            'to_go' => $this->left,
            $snatchTimeColumn => DB::raw(DB::getQueryGrammar()->wrap($snatchTimeColumn).' + '.(int) $snatchTimeIncrement), // @phpstan-ignore argument.type
            'last_action' => $this->dt,
        ];

        if ($leechTimeNoSeederIncrement > 0) {
            $snatchUpdate['leech_time_no_seeder'] = DB::raw(DB::getQueryGrammar()->wrap('leech_time_no_seeder').' + '.(int) $leechTimeNoSeederIncrement); // @phpstan-ignore argument.type
        }

        return $snatchUpdate;
    }
}
