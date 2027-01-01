<?php

declare(strict_types=1);

namespace App\Services\Announce;

use App\DTOs\AnnounceRequestDto;
use App\Support\Cast;
use App\Support\Network;
use App\Support\Network\ClientIpResolver;
use App\Support\NexusContext;
use App\ValueObjects\InfoHash;
use App\ValueObjects\Passkey;
use App\ValueObjects\PeerId;
use Illuminate\Http\Request;

/**
 * Factory that builds AnnounceRequestDto from a raw HTTP request.
 *
 * The side effect of populating SupportContext from the request lives
 * here, not in the DTO itself, so the DTO remains a pure immutable
 * data container that can be constructed in unit tests without
 * booting the Laravel container or touching global state.
 */
final class AnnounceRequestFactory
{
    public function __construct(
        private readonly ClientIpResolver $ipResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public function create(Request $request, array $params): AnnounceRequestDto
    {
        // Side effect: populate per-request SupportContext from the request.
        // This was previously inside AnnounceRequestDto::fromRequest().
        NexusContext::instance()->setFromRequest($request);

        return $this->build($params, $request->header('User-Agent'));
    }

    /**
     * Build a DTO from pre-parsed params without touching global state.
     *
     * Useful in tests and in pipelines where SupportContext is already
     * populated.
     *
     * @param  array<string, mixed>  $params
     */
    public function build(array $params, ?string $userAgent = null): AnnounceRequestDto
    {
        $params['passkey'] = Cast::toStr($params['passkey'] ?? null);
        $params['info_hash'] = Cast::toStr($params['info_hash'] ?? null);
        $params['peer_id'] = Cast::toStr($params['peer_id'] ?? null);
        $params['port'] = Cast::toInt($params['port'] ?? null);
        $params['uploaded'] = Cast::toInt($params['uploaded'] ?? null);
        $params['downloaded'] = Cast::toInt($params['downloaded'] ?? null);
        $params['left'] = Cast::toInt($params['left'] ?? null);
        $params['ipv4'] = Cast::toStr($params['ipv4'] ?? null);
        $params['ipv6'] = Cast::toStr($params['ipv6'] ?? null);
        $passkey = Passkey::fromString($params['passkey']);
        $infoHash = InfoHash::fromBinary($params['info_hash']);
        $peerId = PeerId::fromBinary($params['peer_id']);

        $port = (int) $params['port'];
        $uploaded = (int) $params['uploaded'];
        $downloaded = (int) $params['downloaded'];
        $left = (int) $params['left'];

        $event = $params['event'] ?? null;
        if ($event !== null && ! in_array($event, ['started', 'completed', 'stopped', 'paused'], true)) {
            $event = null;
        }

        $numWant = Cast::toInt($params['numwant'] ?? $params['num_want'] ?? 50);
        if ($numWant < 0) {
            $numWant = 0;
        }
        if ($numWant > 200) {
            $numWant = 200;
        }

        $compact = ! empty($params['compact']);

        $ip = $this->ipResolver->resolve();

        $ipv4 = null;
        $ipv6 = null;
        if (Network::isIpv4($ip)) {
            $ipv4 = $ip;
        } elseif (Network::isIpv6($ip)) {
            $ipv6 = $ip;
        }

        // Client-supplied IP is only honoured when it is a publicly routable
        // address — private/reserved values must never reach the peer list.
        if ($ipv4 === null && ! empty($params['ipv4']) && $this->isPublicIp($params['ipv4'], true)) {
            $ipv4 = $params['ipv4'];
        }
        if ($ipv6 === null && ! empty($params['ipv6']) && $this->isPublicIp($params['ipv6'], false)) {
            $ipv6 = $params['ipv6'];
        }

        return new AnnounceRequestDto(
            passkey: $passkey,
            infoHash: $infoHash,
            peerId: $peerId,
            port: $port,
            uploaded: $uploaded,
            downloaded: $downloaded,
            left: $left,
            event: $event,
            numWant: $numWant,
            compact: $compact,
            ipv4: $ipv4,
            ipv6: $ipv6,
            ip: $ip,
            userAgent: (string) $userAgent,
        );
    }

    private function isPublicIp(string $ip, bool $v4): bool
    {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        $flags |= $v4 ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;

        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
    }
}
