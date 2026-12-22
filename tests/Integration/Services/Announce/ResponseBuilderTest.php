<?php

declare(strict_types=1);

namespace Tests\Integration\Services\Announce;

use App\DTOs\AnnounceRequestDto;
use App\Models\Torrent;
use App\Models\User;
use App\Services\Announce\ResponseBuilder;
use App\ValueObjects\InfoHash;
use App\ValueObjects\Passkey;
use App\ValueObjects\PeerId;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * ResponseBuilder compact peer packing: malformed stored IPs must be
 * skipped rather than corrupting the concatenated binary peer list
 * (deep-audit №6).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class ResponseBuilderTest extends TestCase
{
    use DatabaseTransactions;

    private const PEER_ID = '-qB4500-abcdefghijk0';

    protected function setUp(): void
    {
        parent::setUp();
        defined('TIMENOW') || define('TIMENOW', time());
        defined('MIN_ANNOUNCE_WAIT_SECOND') || define('MIN_ANNOUNCE_WAIT_SECOND', 300);
    }

    private function makeDto(bool $compact): AnnounceRequestDto
    {
        return new AnnounceRequestDto(
            passkey: Passkey::fromString('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'),
            infoHash: InfoHash::fromBinary(str_repeat("\x00", 20)),
            peerId: PeerId::fromBinary(self::PEER_ID),
            port: 6881,
            uploaded: 0,
            downloaded: 0,
            left: 100,
            event: null,
            numWant: 50,
            compact: $compact,
            ipv4: '10.0.0.1',
            ipv6: null,
            ip: '10.0.0.1',
            userAgent: 'Test/1.0',
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertPeer(User $user, Torrent $torrent, array $overrides = []): void
    {
        DB::table('peers')->insert(array_merge([
            'torrent' => $torrent->id,
            'userid' => $user->id,
            'peer_id' => '-qB4500-zzzzzzzzzzz9',
            'ip' => '10.0.0.2',
            'port' => 6881,
            'uploaded' => 0,
            'downloaded' => 0,
            'to_go' => 500,
            'seeder' => 1,
            'started' => now(),
            'last_action' => now(),
            'prev_action' => now(),
            'agent' => 'qBittorrent/4.5.0',
            'passkey' => $user->passkey,
        ], $overrides));
    }

    public function test_compact_peer_list_skips_malformed_ipv4(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create();

        $this->insertPeer($user, $torrent, [
            'peer_id' => '-qB4500-aaaaaaaaaa1',
            'ipv4' => '1.2.3.4',
            'port' => 5000,
        ]);
        $this->insertPeer($user, $torrent, [
            'peer_id' => '-qB4500-bbbbbbbbbb2',
            'ipv4' => '999.999.999.999',
            'port' => 5001,
        ]);

        $builder = new ResponseBuilder($this->makeDto(true), ['id' => $torrent->id]);
        $result = $builder->peerList($torrent->id, $user->id, false);

        $valid = inet_pton('1.2.3.4').pack('n', 5000);
        $this->assertSame($valid, $result['peers']);
    }

    public function test_compact_peer_list_packs_valid_ipv6_and_skips_malformed(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create();

        $this->insertPeer($user, $torrent, [
            'peer_id' => '-qB4500-cccccccccc3',
            'ipv6' => '::1',
            'port' => 5002,
        ]);
        $this->insertPeer($user, $torrent, [
            'peer_id' => '-qB4500-dddddddddd4',
            'ipv6' => 'not-an-ipv6-address',
            'port' => 5003,
        ]);

        $builder = new ResponseBuilder($this->makeDto(true), ['id' => $torrent->id]);
        $result = $builder->peerList($torrent->id, $user->id, false);

        $valid = inet_pton('::1').pack('n', 5002);
        $this->assertSame($valid, $result['peers6']);
    }

    public function test_non_compact_peer_list_returns_ip_strings(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create();

        $this->insertPeer($user, $torrent, [
            'peer_id' => '-qB4500-eeeeeeeeee5',
            'ipv4' => '5.6.7.8',
            'port' => 5004,
        ]);

        $builder = new ResponseBuilder($this->makeDto(false), ['id' => $torrent->id]);
        $result = $builder->peerList($torrent->id, $user->id, false);

        $this->assertCount(1, $result['peers']);
        $this->assertSame('5.6.7.8', $result['peers'][0]['ip']);
        $this->assertSame(5004, $result['peers'][0]['port']);
    }
}
