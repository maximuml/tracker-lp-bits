<?php

declare(strict_types=1);

namespace Tests\Integration\Repositories;

use App\Contracts\Repositories\MeiliSearchRepositoryInterface;
use App\Contracts\Repositories\TorrentDownloadRepositoryInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\Enums\UserClass;
use App\Exceptions\NexusException;
use App\Exceptions\UploadValidationException;
use App\Models\Torrent;
use App\Models\User;
use App\Policies\TorrentPolicy;
use App\Repositories\TorrentEditRepository;
use App\Repositories\TorrentOperationLogRepository;
use App\Repositories\UploadRepository;
use App\Services\TorrentReplacementService;
use App\Services\UploadFileService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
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

        /** @var UploadRepository&MockInterface $uploadMock */
        $uploadMock = Mockery::mock(UploadRepository::class);
        $uploadMock->shouldReceive('getSubCategoriesAndTags')
            ->andReturn(['subCategories' => [], 'tags' => []]);
        $uploadMock->shouldReceive('saveCustomFields');
        $uploadMock->shouldReceive('getHitAndRun')->andReturn(0);
        $uploadMock->shouldReceive('getPrice')->andReturn(0);
        $uploadMock->shouldReceive('getCover')->andReturn('');
        /** @var MeiliSearchRepositoryInterface&MockInterface $meiliSearchMock */
        $meiliSearchMock = Mockery::mock(MeiliSearchRepositoryInterface::class);
        /** @var TorrentReplacementService&MockInterface $replacementMock */
        $replacementMock = Mockery::mock(TorrentReplacementService::class);

        $this->repository = new TorrentEditRepository($uploadMock, new TorrentPolicy, $meiliSearchMock, new TorrentOperationLogRepository, $replacementMock);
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

    public function test_update_replaces_torrent_file_and_metadata(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $torrentId = $this->createTorrent($user->id);
        DB::table('torrents')->where('id', $torrentId)->update([
            'seeders' => 3,
            'leechers' => 2,
            'pieces_hash' => str_repeat('a', 40),
        ]);
        DB::table('peers')->insert([
            'torrent' => $torrentId,
            'peer_id' => random_bytes(20),
            'ip' => '127.0.0.1',
            'port' => 6889,
            'seeder' => 1,
            'userid' => $user->id,
            'passkey' => str_repeat('b', 32),
        ]);

        $originalPath = base_path('torrents/'.$torrentId.'.torrent');
        file_put_contents($originalPath, 'original-torrent-file');

        $replacement = $this->replacementTorrentUpload();
        $request = Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'Updated Torrent Name',
            'descr' => 'Updated description text',
            'type' => $this->categoryId,
        ], [], ['file' => $replacement]);

        $repository = $this->makeRepositoryWithRealReplacementService();
        $torrent = $repository->update($request);

        $this->assertSame($torrentId, $torrent->id);
        $this->assertSame('replacement-root', $torrent->save_as);
        $this->assertSame(300, (int) $torrent->size);
        $this->assertSame(2, (int) $torrent->numfiles);
        $this->assertSame(1, $torrent->type->value);
        $this->assertSame(0, (int) $torrent->seeders);
        $this->assertSame(0, (int) $torrent->leechers);
        $this->assertSame(0, DB::table('peers')->where('torrent', $torrentId)->count());

        $files = DB::table('files')->where('torrent', $torrentId)->orderBy('filename')->pluck('size', 'filename')->all();
        $this->assertSame([
            'dir/file-two.txt' => 200,
            'file-one.txt' => 100,
        ], $files);

        $this->assertFileExists($originalPath);
        $dict = Bencode::load($originalPath);
        $this->assertSame(1, $dict['info']['private']);
        $this->assertSame(sha1(Bencode::encode($dict['info'])), bin2hex((string) $torrent->info_hash));
        $this->assertSame(sha1(str_repeat('B', 20)), $torrent->pieces_hash);

        @unlink($originalPath);
    }

    public function test_replacement_with_same_info_hash_preserves_peers(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $torrentId = $this->createTorrent($user->id);
        $targetPath = base_path('torrents/'.$torrentId.'.torrent');
        file_put_contents($targetPath, 'original-torrent-file');
        $repository = $this->makeRepositoryWithRealReplacementService();

        $repository->update(Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'Updated Torrent Name',
            'descr' => 'Updated description text',
            'type' => $this->categoryId,
        ], [], ['file' => $this->replacementTorrentUpload()]));

        DB::table('torrents')->where('id', $torrentId)->update(['seeders' => 2, 'leechers' => 1]);
        DB::table('peers')->insert([
            'torrent' => $torrentId,
            'peer_id' => random_bytes(20),
            'ip' => '127.0.0.1',
            'port' => 6889,
            'seeder' => 1,
            'userid' => $user->id,
            'passkey' => str_repeat('c', 32),
        ]);

        $torrent = $repository->update(Request::create('/takeedit.php', 'POST', [
            'id' => $torrentId,
            'name' => 'Updated Torrent Name',
            'descr' => 'Updated description text',
            'type' => $this->categoryId,
        ], [], ['file' => $this->replacementTorrentUpload(['comment' => 'root metadata changed'])]));

        $this->assertSame(2, (int) $torrent->seeders);
        $this->assertSame(1, (int) $torrent->leechers);
        $this->assertSame(1, DB::table('peers')->where('torrent', $torrentId)->count());

        @unlink($targetPath);
    }

    public function test_replacement_rejects_info_hash_already_used_by_another_torrent(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $firstId = $this->createTorrent($user->id);
        $secondId = $this->createTorrent($user->id);
        $firstPath = base_path('torrents/'.$firstId.'.torrent');
        $secondPath = base_path('torrents/'.$secondId.'.torrent');
        file_put_contents($firstPath, 'first-original');
        file_put_contents($secondPath, 'second-original');

        $repository = $this->makeRepositoryWithRealReplacementService();
        $repository->update(Request::create('/takeedit.php', 'POST', [
            'id' => $firstId,
            'name' => 'First Torrent',
            'descr' => 'description',
            'type' => $this->categoryId,
        ], [], ['file' => $this->replacementTorrentUpload()]));

        try {
            $repository->update(Request::create('/takeedit.php', 'POST', [
                'id' => $secondId,
                'name' => 'Second Torrent',
                'descr' => 'description',
                'type' => $this->categoryId,
            ], [], ['file' => $this->replacementTorrentUpload()]));
            $this->fail('Duplicate replacement info hash must be rejected');
        } catch (UploadValidationException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }

        $this->assertSame('second-original', file_get_contents($secondPath));
        $this->assertSame('Original Torrent', DB::table('torrents')->where('id', $secondId)->value('name'));

        @unlink($firstPath);
        @unlink($secondPath);
    }

    public function test_invalid_replacement_does_not_touch_existing_torrent_file(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $torrentId = $this->createTorrent($user->id);
        $originalHash = (string) DB::table('torrents')->where('id', $torrentId)->value('info_hash');
        $originalPath = base_path('torrents/'.$torrentId.'.torrent');
        file_put_contents($originalPath, 'original-torrent-file');

        $badPath = tempnam(sys_get_temp_dir(), 'bad_torrent_');
        file_put_contents($badPath, 'not bencoded');
        $badUpload = new UploadedFile($badPath, 'bad.torrent', 'application/x-bittorrent', null, true);

        try {
            $this->makeRepositoryWithRealReplacementService()->update(Request::create('/takeedit.php', 'POST', [
                'id' => $torrentId,
                'name' => 'Updated Torrent Name',
                'descr' => 'description',
                'type' => $this->categoryId,
            ], [], ['file' => $badUpload]));
            $this->fail('Invalid bencode must be rejected');
        } catch (UploadValidationException $e) {
            $this->assertSame('file', $e->field());
        }

        $this->assertSame('original-torrent-file', file_get_contents($originalPath));
        $this->assertSame($originalHash, (string) DB::table('torrents')->where('id', $torrentId)->value('info_hash'));

        @unlink($originalPath);
        @unlink($badPath);
    }

    public function test_replacement_rejects_piece_count_mismatch(): void
    {
        /** @var User $user */
        $user = User::factory()->class(UserClass::USER->value)->create();
        Auth::login($user);

        $torrentId = $this->createTorrent($user->id);
        $originalPath = base_path('torrents/'.$torrentId.'.torrent');
        file_put_contents($originalPath, 'original-torrent-file');

        try {
            $this->makeRepositoryWithRealReplacementService()->update(Request::create('/takeedit.php', 'POST', [
                'id' => $torrentId,
                'name' => 'Updated Torrent Name',
                'descr' => 'description',
                'type' => $this->categoryId,
            ], [], ['file' => $this->replacementTorrentUpload([], ['pieces' => str_repeat('B', 40)])]));
            $this->fail('A piece-count mismatch must be rejected');
        } catch (UploadValidationException $e) {
            $this->assertSame('file', $e->field());
        }

        $this->assertSame('original-torrent-file', file_get_contents($originalPath));

        @unlink($originalPath);
    }

    private function makeRepositoryWithRealReplacementService(): TorrentEditRepository
    {
        /** @var UploadRepository&MockInterface $uploadMock */
        $uploadMock = Mockery::mock(UploadRepository::class);
        $uploadMock->shouldReceive('getSubCategoriesAndTags')
            ->andReturn(['subCategories' => [], 'tags' => []]);
        $uploadMock->shouldReceive('saveCustomFields');
        $uploadMock->shouldReceive('getHitAndRun')->andReturn(0);
        $uploadMock->shouldReceive('getPrice')->andReturn(0);
        $uploadMock->shouldReceive('getCover')->andReturn('');
        $uploadMock->shouldReceive('getApprovalStatus')->andReturn(0);

        $replacementService = new TorrentReplacementService(
            new UploadFileService,
            app(TorrentRepositoryInterface::class),
            app(TorrentDownloadRepositoryInterface::class),
        );

        /** @var MeiliSearchRepositoryInterface&MockInterface $meiliSearchMock */
        $meiliSearchMock = Mockery::mock(MeiliSearchRepositoryInterface::class);

        return new TorrentEditRepository(
            $uploadMock,
            new TorrentPolicy,
            $meiliSearchMock,
            new TorrentOperationLogRepository,
            $replacementService,
        );
    }

    /**
     * @param  array<string, mixed>  $extraFields
     * @param  array<string, mixed>  $infoOverrides
     */
    private function replacementTorrentUpload(array $extraFields = [], array $infoOverrides = []): UploadedFile
    {
        $info = [
            'name' => 'replacement-root',
            'piece length' => 1048576,
            'pieces' => str_repeat('B', 20),
            'files' => [
                ['length' => 100, 'path' => ['file-one.txt']],
                ['length' => 200, 'path' => ['dir', 'file-two.txt']],
            ],
        ];
        $data = [
            'announce' => 'http://example.test/announce.php',
            'info' => array_merge($info, $infoOverrides),
        ] + $extraFields;

        $path = tempnam(sys_get_temp_dir(), 'replacement_torrent_');
        file_put_contents($path, Bencode::encode($data));

        return new UploadedFile($path, 'replacement.torrent', 'application/x-bittorrent', null, true);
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
