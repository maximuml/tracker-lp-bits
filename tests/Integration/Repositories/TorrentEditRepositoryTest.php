<?php

declare(strict_types=1);

namespace Tests\Integration\Repositories;

use App\Contracts\Repositories\MeiliSearchRepositoryInterface;
use App\Enums\UserClass;
use App\Exceptions\NexusException;
use App\Exceptions\UploadValidationException;
use App\Models\Torrent;
use App\Models\User;
use App\Policies\TorrentPolicy;
use App\Repositories\TorrentDownloadRepository;
use App\Repositories\TorrentEditRepository;
use App\Repositories\TorrentOperationLogRepository;
use App\Repositories\TorrentRepository;
use App\Repositories\UploadRepository;
use App\Services\UploadFileService;
use App\Support\Config\SiteConfig;
use App\Support\Permissions;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Mockery;
use Rhilip\Bencode\Bencode;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Unit tests for TorrentEditRepository.
 *
 * Covers update() error guards (unauthenticated, missing id, torrent not
 * found, not-owner, missing form data, invalid category) and a successful
 * owner edit.
 *
 * UploadRepository is mocked to isolate the edit logic from the upload
 * pipeline (sub-category/tag validation, custom fields, cover extraction).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class TorrentEditRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    private TorrentEditRepository $repository;

    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        Permissions::resetState();

        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('torrent_extras')->delete();
        DB::table('torrent_tags')->delete();
        DB::table('torrents')->delete();
        DB::table('categories')->delete();
        DB::table('users')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        $this->categoryId = (int) DB::table('categories')->insertGetId([
            'name' => 'Movies',
            'mode' => 1,
            'class_name' => 'movies',
        ]);

        $uploadMock = Mockery::mock(UploadRepository::class);
        $uploadMock->shouldReceive('getSubCategoriesAndTags')
            ->andReturn(['subCategories' => [], 'tags' => []]);
        $uploadMock->shouldReceive('saveCustomFields');
        $uploadMock->shouldReceive('getHitAndRun')->andReturn(0);
        $uploadMock->shouldReceive('getPrice')->andReturn(0);
        $uploadMock->shouldReceive('getCover')->andReturn('');
        $uploadMock->shouldReceive('getApprovalStatus')->andReturn(0);

        $this->repository = new TorrentEditRepository(
            $uploadMock, // @phpstan-ignore argument.type
            new TorrentPolicy,
            Mockery::mock(MeiliSearchRepositoryInterface::class),
            new TorrentOperationLogRepository,
            app(UploadFileService::class),
            app(TorrentRepository::class),
            app(TorrentDownloadRepository::class),
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_update_throws_when_not_authenticated(): void
    {
        $request = Request::create('/takeedit.php', 'POST', ['id' => 1]);

        $this->expectException(NexusException::class);

        $this->repository->update($request);
    }

    public function test_update_throws_when_id_is_missing(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $request = Request::create('/takeedit.php', 'POST', []);

        $this->expectException(NexusException::class);

        $this->repository->update($request);
    }

    public function test_update_throws_when_torrent_not_found(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $request = Request::create('/takeedit.php', 'POST', ['id' => 99999]);

        $this->expectException(NexusException::class);

        $this->repository->update($request);
    }

    public function test_update_throws_when_not_owner_and_cannot_manage(): void
    {
        /** @var User $owner */
        $owner = User::factory()->class(UserClass::USER->value)->create();
        /** @var User $other */
        $other = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($other);

        $torrentId = $this->createTorrent($owner->id);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'New Name',
            'descr' => 'New description',
            'type' => $this->categoryId,
        ]);

        $this->expectException(NexusException::class);

        $this->repository->update($request);
    }

    public function test_update_throws_when_name_is_empty(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $torrentId = $this->createTorrent($user->id);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => '',
            'descr' => 'description',
            'type' => $this->categoryId,
        ]);

        $this->expectException(NexusException::class);

        $this->repository->update($request);
    }

    public function test_update_throws_when_descr_is_empty(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $torrentId = $this->createTorrent($user->id);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'New Name',
            'descr' => '',
            'type' => $this->categoryId,
        ]);

        $this->expectException(NexusException::class);

        $this->repository->update($request);
    }

    public function test_update_throws_when_category_not_found(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $torrentId = $this->createTorrent($user->id);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'New Name',
            'descr' => 'description',
            'type' => 99999,
        ]);

        $this->expectException(NexusException::class);

        $this->repository->update($request);
    }

    public function test_update_succeeds_as_owner(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $torrentId = $this->createTorrent($user->id);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'Updated Torrent Name',
            'descr' => 'Updated description text',
            'type' => $this->categoryId,
            'anonymous' => 1,
        ]);

        $torrent = $this->repository->update($request);

        $this->assertSame($torrentId, $torrent->id);
        $this->assertSame('Updated Torrent Name', $torrent->name);
        $this->assertSame(1, (int) $torrent->anonymous);

        $row = DB::table('torrents')->where('id', $torrentId)->first();
        $this->assertNotNull($row);
        $this->assertSame('Updated Torrent Name', $row->name);
        $this->assertSame(1, (int) $row->anonymous);

        $extra = DB::table('torrent_extras')->where('torrent_id', $torrentId)->first();
        $this->assertNotNull($extra);
        $this->assertSame('Updated description text', $extra->descr);
    }

    public function test_update_clears_url_field(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $torrentId = $this->createTorrent($user->id);
        DB::table('torrents')->where('id', $torrentId)->update(['url' => 123]);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'Updated Name',
            'descr' => 'description',
            'type' => $this->categoryId,
        ]);

        $this->repository->update($request);

        $row = DB::table('torrents')->where('id', $torrentId)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->url);
    }

    public function test_replace_torrent_file_recomputes_everything_and_resets_swarm(): void
    {
        /** @var User $owner */
        $owner = User::factory()->class(UserClass::USER->value)->create();
        /** @var User $staff */
        $staff = User::factory()->class(15)->create();
        Auth::login($staff);

        $torrentId = $this->createTorrent($owner->id);
        DB::table('torrents')->where('id', $torrentId)->update(['size' => 1024, 'numfiles' => 1, 'seeders' => 8, 'leechers' => 3]);
        DB::table('files')->insert(['torrent' => $torrentId, 'filename' => 'old-file.mkv', 'size' => 1024]);
        DB::table('peers')->insert([
            'torrent' => $torrentId,
            'peer_id' => random_bytes(20),
            'userid' => $owner->id,
            'ip' => '127.0.0.1',
            'port' => 6881,
        ]);
        $oldInfoHash = (string) DB::table('torrents')->where('id', $torrentId)->value('info_hash');

        $torrentDir = sys_get_temp_dir().'/replace-test-'.bin2hex(random_bytes(4));
        mkdir($torrentDir, 0o777, true);
        Settings::saveBatch('main', ['torrent_dir' => $torrentDir]);
        Settings::resetCache();

        [$content, $expectedSize] = $this->buildTorrentPayload('new-release', [
            ['new-file-a.mkv', 5000],
            ['sub/new-file-b.mkv', 7000],
        ]);
        $tmpFile = tempnam(sys_get_temp_dir(), 'up').'.torrent';
        file_put_contents($tmpFile, $content);
        $uploadedFile = new UploadedFile($tmpFile, 'replacement.torrent', 'application/x-bittorrent', null, true);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'Updated Torrent Name',
            'descr' => 'Updated description text',
            'type' => $this->categoryId,
        ]);
        $request->files->set('file', $uploadedFile);

        $this->repository->update($request);

        $row = DB::table('torrents')->where('id', $torrentId)->first();
        $this->assertNotNull($row);
        $this->assertSame($expectedSize, (int) $row->size);
        $this->assertSame(2, (int) $row->numfiles);
        $this->assertSame('replacement.torrent', $row->filename);
        $this->assertSame('new-release', $row->save_as);
        $this->assertNotSame($oldInfoHash, $row->info_hash);
        $this->assertNotNull($row->pieces_hash);

        $files = DB::table('files')->where('torrent', $torrentId)->orderBy('filename')->pluck('filename')->all();
        $this->assertSame(['new-file-a.mkv', 'sub/new-file-b.mkv'], $files);
        $this->assertSame(0, DB::table('peers')->where('torrent', $torrentId)->count());
        // Devin Review: the denormalized counters must reset with the
        // swarm — they are incremented per peer join, so stale values
        // would inflate every future count.
        $this->assertSame(0, (int) $row->seeders);
        $this->assertSame(0, (int) $row->leechers);

        // The written .torrent must exist on disk and decode to the new info.
        $written = $torrentDir.'/'.$torrentId.'.torrent';
        $this->assertFileExists($written);
        $dict = Bencode::load($written);
        $this->assertSame(1, $dict['info']['private']);
        $this->assertSame('new-release', $dict['info']['name']);
    }

    public function test_replace_torrent_file_rejected_for_non_staff_owner(): void
    {
        /** @var User $owner */
        $owner = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($owner);

        $torrentId = $this->createTorrent($owner->id);
        [$content] = $this->buildTorrentPayload('x', [['f.mkv', 100]]);
        $tmpFile = tempnam(sys_get_temp_dir(), 'up').'.torrent';
        file_put_contents($tmpFile, $content);
        $uploadedFile = new UploadedFile($tmpFile, 'replacement.torrent', 'application/x-bittorrent', null, true);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'Name',
            'descr' => 'description',
            'type' => $this->categoryId,
        ]);
        $request->files->set('file', $uploadedFile);

        $this->expectException(NexusException::class);
        $this->repository->update($request);
    }

    public function test_replace_torrent_file_rejected_when_hash_belongs_to_other_torrent(): void
    {
        /** @var User $staff */
        $staff = User::factory()->class(15)->create();
        Auth::login($staff);

        $otherTorrentId = $this->createTorrent($staff->id);
        [$content] = $this->buildTorrentPayload('dup-release', [['f.mkv', 100]]);
        // Point the first torrent at the hash the replacement would produce.
        $dict = Bencode::decode($content);
        // The hash is computed over the normalized info — private flag and
        // source marker are injected before hashing.
        $dict['info']['private'] = 1;
        $cfg = SiteConfig::current();
        $dict['info']['source'] = sprintf('[%s] %s', $cfg->basic->baseUrl(), $cfg->basic->siteName());
        $infoHash = pack('H*', sha1(Bencode::encode($dict['info'])));
        DB::table('torrents')->where('id', $otherTorrentId)->update(['info_hash' => $infoHash]);

        $targetId = $this->createTorrent($staff->id);
        $tmpFile = tempnam(sys_get_temp_dir(), 'up').'.torrent';
        file_put_contents($tmpFile, $content);
        $uploadedFile = new UploadedFile($tmpFile, 'replacement.torrent', 'application/x-bittorrent', null, true);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $targetId,
            'name' => 'Name',
            'descr' => 'description',
            'type' => $this->categoryId,
        ]);
        $request->files->set('file', $uploadedFile);

        $this->expectException(NexusException::class);
        $this->repository->update($request);
    }

    public function test_identical_reupload_preserves_swarm_state(): void
    {
        /** @var User $staff */
        $staff = User::factory()->class(15)->create();
        Auth::login($staff);

        $torrentDir = sys_get_temp_dir().'/replace-test-'.bin2hex(random_bytes(4));
        mkdir($torrentDir, 0o777, true);
        Settings::saveBatch('main', ['torrent_dir' => $torrentDir]);
        Settings::resetCache();

        $torrentId = $this->createTorrent($staff->id);
        [$content] = $this->buildTorrentPayload('same-release', [['f.mkv', 100]]);
        // Align the row hash with what the normalized upload will produce —
        // an identical re-upload must be a no-op for the swarm.
        $dict = Bencode::decode($content);
        $cfg = SiteConfig::current();
        $dict['info']['private'] = 1;
        $dict['info']['source'] = sprintf('[%s] %s', $cfg->basic->baseUrl(), $cfg->basic->siteName());
        DB::table('torrents')->where('id', $torrentId)->update([
            'info_hash' => pack('H*', sha1(Bencode::encode($dict['info']))),
            'seeders' => 5,
            'leechers' => 2,
        ]);
        DB::table('files')->insert(['torrent' => $torrentId, 'filename' => 'f.mkv', 'size' => 100]);
        DB::table('peers')->insert([
            'torrent' => $torrentId,
            'peer_id' => random_bytes(20),
            'userid' => $staff->id,
            'ip' => '127.0.0.1',
            'port' => 6881,
        ]);

        $tmpFile = tempnam(sys_get_temp_dir(), 'up').'.torrent';
        file_put_contents($tmpFile, $content);
        $uploadedFile = new UploadedFile($tmpFile, 'same.torrent', 'application/x-bittorrent', null, true);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'Name',
            'descr' => 'description',
            'type' => $this->categoryId,
        ]);
        $request->files->set('file', $uploadedFile);

        $this->repository->update($request);

        // Devin Review: an identical re-upload must not wipe peer rows —
        // traffic accounting needs their baselines — nor the counters.
        $this->assertSame(1, DB::table('peers')->where('torrent', $torrentId)->count());
        $row = DB::table('torrents')->where('id', $torrentId)->first();
        $this->assertNotNull($row);
        $this->assertSame(5, (int) $row->seeders);
        $this->assertSame(2, (int) $row->leechers);
    }

    public function test_replacement_rejects_wrong_piece_count(): void
    {
        /** @var User $staff */
        $staff = User::factory()->class(15)->create();
        Auth::login($staff);

        $torrentId = $this->createTorrent($staff->id);
        // Two pieces of hashes for content that fits in one — corrupt.
        $info = [
            'name' => 'broken',
            'piece length' => 262144,
            'pieces' => random_bytes(40),
            'length' => 100,
        ];
        $tmpFile = tempnam(sys_get_temp_dir(), 'up').'.torrent';
        file_put_contents($tmpFile, Bencode::encode(['info' => $info]));
        $uploadedFile = new UploadedFile($tmpFile, 'broken.torrent', 'application/x-bittorrent', null, true);

        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'Name',
            'descr' => 'description',
            'type' => $this->categoryId,
        ]);
        $request->files->set('file', $uploadedFile);

        $this->expectException(UploadValidationException::class);
        $this->repository->update($request);
    }

    /**
     * Build a minimal valid v1 torrent payload. Returns [bencoded, totalSize]
     * — the normalization in parseAndNormalizeTorrent adds private/source
     * AFTER this, so the asserted size bookkeeping is content-only.
     *
     * @param  list<array{0: string, 1: int}>  $files
     * @return array{0: string, 1: int}
     */
    private function buildTorrentPayload(string $name, array $files): array
    {
        $pieceLength = 262144;
        $total = 0;
        if (count($files) === 1) {
            $info = [
                'name' => $name,
                'piece length' => $pieceLength,
                'pieces' => random_bytes(20),
                'length' => $files[0][1],
            ];
            $total = $files[0][1];
        } else {
            $flist = [];
            foreach ($files as [$path, $size]) {
                $flist[] = [
                    'length' => $size,
                    'path' => explode('/', $path),
                ];
                $total += $size;
            }
            $piecesCount = max(1, (int) ceil($total / $pieceLength));
            $info = [
                'name' => $name,
                'piece length' => $pieceLength,
                'pieces' => random_bytes(20 * $piecesCount),
                'files' => $flist,
            ];
        }

        return [Bencode::encode(['info' => $info]), $total];
    }

    private function createTorrent(int $ownerId): int
    {
        return (int) DB::table('torrents')->insertGetId([
            'name' => 'Original Torrent',
            'filename' => 'test.torrent',
            'save_as' => 'test',
            'category' => $this->categoryId,
            'size' => 1024,
            'type' => 0,
            'numfiles' => 1,
            'owner' => $ownerId,
            'info_hash' => random_bytes(20),
            'visible' => 1,
            'banned' => 0,
            'added' => now()->toDateTimeString(),
        ]);
    }
}
