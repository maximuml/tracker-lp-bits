<?php

declare(strict_types=1);

namespace App\Services\Announce;

use App\DTOs\AnnounceRequestDto;
use App\Exceptions\TrackerException;
use App\Exceptions\TrackerWarningException;
use App\Models\Peer;
use App\Models\Torrent;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Strings;

final class ResponseBuilder
{
    /**
     * @param  array<string, mixed>|null  $torrent
     */
    public function __construct(
        private readonly AnnounceRequestDto $dto,
        private readonly ?array $torrent = null,
        private readonly int $baseInterval = MIN_ANNOUNCE_WAIT_SECOND,
        private readonly int $realAnnounceInterval = MIN_ANNOUNCE_WAIT_SECOND,
    ) {}

    /**
     * @param  array<string, mixed>  $torrent
     */
    public function withTorrent(array $torrent): self
    {
        return new self($this->dto, $torrent, $this->baseInterval, $this->realAnnounceInterval);
    }

    /**
     * Returns a new instance with the resolved announce interval.
     */
    public function withRealAnnounceInterval(int $interval): self
    {
        return new self($this->dto, $this->torrent, $this->baseInterval, $interval);
    }

    public function initial(int $torrentId): InitialResponseResult
    {
        $announceInterval = (int) SiteConfig::current()->main->announceInterval(1800);
        $annInterTwoAge = (int) SiteConfig::current()->main->annintertwoage(0);
        $annInterTwo = (int) SiteConfig::current()->main->annintertwo(0);
        $annInterThreeAge = (int) SiteConfig::current()->main->anninterthreeage(0);
        $annInterThree = (int) SiteConfig::current()->main->anninterthree(0);
        $autocleanIntervalOne = (int) SiteConfig::current()->main->autocleanIntervalOne(900);

        /** @var array{ts: int|string, times_completed: int|string, ...} $torrentRow */
        $torrentRow = $this->torrent ?? [];
        $begin = (int) ($announceInterval / 2);
        $end1 = (int) (($announceInterval + $annInterTwo) / 2);
        $end2 = (int) (($annInterTwo + $annInterThree) / 2);

        $realInterval = random_int($begin, $end1);
        if ($annInterThreeAge && $annInterThree > MIN_ANNOUNCE_WAIT_SECOND && (TIMENOW - Cast::toInt($torrentRow['ts'] ?? null)) >= ($annInterThreeAge * 86400)) {
            $realInterval = random_int($end2, $annInterThree);
        } elseif ($annInterTwoAge && $annInterTwo > MIN_ANNOUNCE_WAIT_SECOND && (TIMENOW - Cast::toInt($torrentRow['ts'] ?? null)) >= ($annInterTwoAge * 86400)) {
            $realInterval = random_int($end1, $end2);
        }

        $counts = $this->countPeers($torrentId) ?: (object) ['seeders' => 0, 'leechers' => 0];
        /** @var \stdClass&object{seeders: int|string, leechers: int|string} $counts */
        $response = [
            'interval' => $realInterval,
            'min interval' => MIN_ANNOUNCE_WAIT_SECOND,
            'complete' => (int) ($counts->seeders ?? 0),
            'incomplete' => (int) ($counts->leechers ?? 0),
            'downloaded' => Cast::toInt($torrentRow['times_completed'] ?? null),
            'peers' => $this->dto->compact ? '' : [],
            'peers6' => '',
        ];

        return new InitialResponseResult($response, $realInterval, $autocleanIntervalOne);
    }

    /**
     * @return array<string, mixed>
     */
    public function peerList(int $torrentId, int $userId, bool $seeder): array
    {
        $counts = $this->countPeers($torrentId) ?: (object) ['seeders' => 0, 'leechers' => 0];
        /** @var \stdClass&object{seeders: int|string, leechers: int|string} $counts */
        $complete = (int) ($counts->seeders ?? 0);
        $incomplete = (int) ($counts->leechers ?? 0);
        $downloaded = Cast::toInt(Torrent::query()->where('id', $torrentId)->value('times_completed') ?? null);

        $peerIdBinary = $this->dto->peerId->toBinary();

        $peers = $this->dto->compact ? '' : [];
        $peers6 = '';

        if ($this->dto->event !== 'stopped') {
            $query = Peer::query()
                ->where('torrent', $torrentId)
                ->where(function ($q) use ($peerIdBinary, $userId) {
                    $q->where('peer_id', '!=', $peerIdBinary)
                        ->orWhere('userid', '!=', $userId);
                })
                ->limit($this->dto->numWant);

            if ($seeder) {
                $query->where('seeder', 0);
            }

            foreach ($query->toBase()->inRandomOrder()->get() as $row) {
                /** @var object{ipv4: string|null, ipv6: string|null, port: int|string, peer_id: string} $row */
                if ($this->dto->compact) {
                    /** @var string $peers */
                    if (! empty($row->ipv4)) {
                        // Deep-audit №6: a malformed stored IP makes
                        // inet_pton return false — concatenated as an empty
                        // string, the port bytes then shift every peer after
                        // it. Skip the peer instead of corrupting the list.
                        $packed4 = inet_pton((string) $row->ipv4);
                        if ($packed4 !== false) {
                            $peers .= $packed4.pack('n', (int) $row->port);
                        }
                    }
                    if (! empty($row->ipv6)) {
                        $packed6 = inet_pton((string) $row->ipv6);
                        if ($packed6 !== false) {
                            $peers6 .= $packed6.pack('n', (int) $row->port);
                        }
                    }
                } else {
                    /** @var array<int, array<string, mixed>> $peers */
                    $ip = ! empty($row->ipv4) ? $row->ipv4 : ($row->ipv6 ?? '');
                    $peers[] = [
                        'peer id' => Strings::padHash($row->peer_id),
                        'ip' => $ip,
                        'port' => (int) $row->port,
                    ];
                }
            }
        }

        $repDict = [
            'interval' => $this->realAnnounceInterval,
            'min interval' => MIN_ANNOUNCE_WAIT_SECOND,
            'complete' => $complete,
            'incomplete' => $incomplete,
            'downloaded' => $downloaded,
            'peers' => $peers,
        ];

        if ($this->dto->compact) {
            $repDict['peers6'] = $peers6;
        }

        return $repDict;
    }

    public function countPeers(int $torrentId): ?\stdClass
    {
        return Peer::query()
            ->where('torrent', $torrentId)
            ->selectRaw('SUM(CASE WHEN seeder = 1 THEN 1 ELSE 0 END) as seeders, SUM(CASE WHEN seeder = 0 THEN 1 ELSE 0 END) as leechers')
            ->toBase()
            ->first();
    }

    public function warn(string $message, int $interval = 7200): never
    {
        if ($this->dto->event !== null && in_array($this->dto->event, ['completed', 'stopped'], true)) {
            throw TrackerException::failure($message);
        }

        $torrentValues = is_array($this->torrent) ? $this->torrent : [];
        /** @var array{seeders: int|string, leechers: int|string, times_completed: int|string, ...} $torrentValues */
        $base = [
            'interval' => $this->baseInterval,
            'min interval' => MIN_ANNOUNCE_WAIT_SECOND,
            'complete' => (int) ($torrentValues['seeders'] ?? 0),
            'incomplete' => (int) ($torrentValues['leechers'] ?? 0),
            'downloaded' => (int) ($torrentValues['times_completed'] ?? 0),
            'peers' => $this->dto->compact ? '' : [],
        ];

        if ($this->dto->compact) {
            $base['peers6'] = '';
        }

        throw new TrackerWarningException($message, $base, $interval);
    }
}
