<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TorrentApprovalStatus;
use App\Enums\UserClass;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\SearchBox;
use App\Models\Torrent;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Rhilip\Bencode\Bencode;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * W1-06: HTTP contract tests for torrent edit/upload mutations.
 * Tests FormRequest validation, authorization via TorrentPolicy,
 * HTTP method boundaries, and legacy redirect behavior.
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class TorrentHttpTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null', 'app.debug' => false]);
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    // ─── Authentication ────────────────────────────────────────────────

    public function test_takeedit_redirects_unauthenticated_user(): void
    {
        $this->post('/takeedit', [
            'id' => 1,
            'name' => 'Test',
            'descr' => 'Test',
            'type' => 1,
        ])
            ->assertRedirect();
    }

    public function test_takeupload_redirects_unauthenticated_user(): void
    {
        $this->post('/takeupload', [
            'descr' => 'Test',
            'type' => 1,
        ])
            ->assertRedirect();
    }

    // ─── FormRequest validation ──────────────────────────────────────

    public function test_takeedit_validates_required_id(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $this->withNexusCookie($user)
            ->post('/takeedit', [
                'name' => 'Test',
                'descr' => 'Test',
                'type' => 1,
                // id missing
            ])
            ->assertRedirect();
    }

    public function test_takeedit_validates_required_name(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $this->withNexusCookie($user)
            ->post('/takeedit', [
                'id' => 1,
                'descr' => 'Test',
                'type' => 1,
                // name missing
            ])
            ->assertRedirect();
    }

    public function test_takeedit_validates_required_descr(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $this->withNexusCookie($user)
            ->post('/takeedit', [
                'id' => 1,
                'name' => 'Test',
                'type' => 1,
                // descr missing
            ])
            ->assertRedirect();
    }

    public function test_takeedit_validates_required_type(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $this->withNexusCookie($user)
            ->post('/takeedit', [
                'id' => 1,
                'name' => 'Test',
                'descr' => 'Test',
                // type missing
            ])
            ->assertRedirect();
    }

    // ─── Authorization ──────────────────────────────────────────────────

    public function test_takeedit_permission_denied_for_non_owner(): void
    {
        /** @var User $owner */
        $owner = User::factory()->create();
        /** @var User $other */
        $other = User::factory()->create(['class' => 1]);
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create(['owner' => $owner->id, 'name' => 'Original']);
        $torrentId = $torrent->id;

        $this->withNexusCookie($other)
            ->post('/takeedit', [
                'id' => (string) $torrent->id,
                'name' => 'Hacked',
                'descr' => 'Hacked',
                'type' => 1,
            ]);

        // Security guarantee: torrent name must not be changed by non-owner
        $this->assertSame('Original', Torrent::query()->where('id', $torrentId)->value('name'));
    }

    public function test_takeedit_replaces_torrent_file_for_owner(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::POWER_USER->value]);
        $categoryId = (int) DB::table('categories')->where('mode', SearchBox::getBrowseMode())->value('id');
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create([
            'owner' => $user->id,
            'category' => $categoryId,
            'approval_status' => TorrentApprovalStatus::ALLOW->value,
        ]);

        $data = [
            'announce' => 'http://example.test/announce.php',
            'info' => [
                'name' => 'replacement-root',
                'piece length' => 1048576,
                'pieces' => str_repeat('B', 20),
                'length' => 100,
            ],
        ];
        $path = tempnam(sys_get_temp_dir(), 'replacement_torrent_');
        file_put_contents($path, Bencode::encode($data));
        $replacement = new UploadedFile($path, 'replacement.torrent', 'application/x-bittorrent', null, true);

        $this->withNexusCookie($user)
            ->post('/takeedit', [
                'id' => $torrent->id,
                'name' => 'Updated name',
                'descr' => 'Updated description',
                'type' => $categoryId,
                'file' => $replacement,
            ])
            ->assertRedirect('/web/details/'.$torrent->id.'?edited=1');

        $torrent->refresh();
        $this->assertSame('replacement-root', $torrent->save_as);
        $this->assertSame(100, (int) $torrent->size);
        $this->assertSame(1, (int) $torrent->numfiles);
        $this->assertSame('replacement.torrent', $torrent->filename);
        $this->assertSame(TorrentApprovalStatus::NONE->value, (int) $torrent->approval_status);
        $this->assertSame(100, (int) DB::table('files')->where('torrent', $torrent->id)->value('size'));

        $storedPath = base_path('torrents/'.$torrent->id.'.torrent');
        $this->assertFileExists($storedPath);
        $stored = Bencode::load($storedPath);
        $this->assertSame('replacement-root', $stored['info']['name']);
        $this->assertSame(1, $stored['info']['private']);

        @unlink($storedPath);
        @unlink($path);
    }

    public function test_takeedit_replacement_preserves_denied_approval_state(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::POWER_USER->value]);
        $categoryId = (int) DB::table('categories')->where('mode', SearchBox::getBrowseMode())->value('id');
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create([
            'owner' => $user->id,
            'category' => $categoryId,
            'approval_status' => TorrentApprovalStatus::DENY->value,
            'banned' => true,
            'visible' => false,
        ]);

        $data = [
            'announce' => 'http://example.test/announce.php',
            'info' => [
                'name' => 'replacement-root',
                'piece length' => 1048576,
                'pieces' => str_repeat('B', 20),
                'length' => 100,
            ],
        ];
        $path = tempnam(sys_get_temp_dir(), 'replacement_torrent_');
        file_put_contents($path, Bencode::encode($data));
        $replacement = new UploadedFile($path, 'replacement.torrent', 'application/x-bittorrent', null, true);

        $this->withNexusCookie($user)
            ->post('/takeedit', [
                'id' => $torrent->id,
                'name' => 'Updated name',
                'descr' => 'Updated description',
                'type' => $categoryId,
                'file' => $replacement,
            ])
            ->assertRedirect('/web/details/'.$torrent->id.'?edited=1');

        $torrent->refresh();
        $this->assertSame(TorrentApprovalStatus::DENY->value, (int) $torrent->approval_status);
        $this->assertTrue((bool) $torrent->banned);
        $this->assertFalse((bool) $torrent->visible);

        @unlink(base_path('torrents/'.$torrent->id.'.torrent'));
        @unlink($path);
    }

    public function test_takeedit_invalid_replacement_returns_file_validation_error(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => UserClass::POWER_USER->value]);
        $categoryId = (int) DB::table('categories')->where('mode', SearchBox::getBrowseMode())->value('id');
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create(['owner' => $user->id, 'category' => $categoryId]);

        $path = tempnam(sys_get_temp_dir(), 'bad_torrent_');
        file_put_contents($path, 'not bencoded');
        $replacement = new UploadedFile($path, 'bad.torrent', 'application/x-bittorrent', null, true);

        $this->withNexusCookie($user)
            ->from('/edit?id='.$torrent->id)
            ->post('/takeedit', [
                'id' => $torrent->id,
                'name' => 'Updated name',
                'descr' => 'Updated description',
                'type' => $categoryId,
                'file' => $replacement,
            ])
            ->assertRedirect('/edit?id='.$torrent->id)
            ->assertSessionHasErrors('file');

        $this->withNexusCookie($user)
            ->get('/edit?id='.$torrent->id)
            ->assertOk()
            ->assertSee('value="Updated name"', false)
            ->assertSee('Updated description', false);

        @unlink($path);
    }

    public function test_takeedit_replacement_requires_upload_permission(): void
    {
        /** @var User $user */
        $user = User::factory()->create([
            'class' => UserClass::POWER_USER->value,
            'uploadpos' => false,
        ]);
        $categoryId = (int) DB::table('categories')->where('mode', SearchBox::getBrowseMode())->value('id');
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create(['owner' => $user->id, 'category' => $categoryId]);
        $originalPath = base_path('torrents/'.$torrent->id.'.torrent');
        file_put_contents($originalPath, 'original-torrent-file');

        $data = [
            'announce' => 'http://example.test/announce.php',
            'info' => [
                'name' => 'replacement-root',
                'piece length' => 1048576,
                'pieces' => str_repeat('B', 20),
                'length' => 100,
            ],
        ];
        $path = tempnam(sys_get_temp_dir(), 'replacement_torrent_');
        file_put_contents($path, Bencode::encode($data));
        $replacement = new UploadedFile($path, 'replacement.torrent', 'application/x-bittorrent', null, true);

        $this->withNexusCookie($user)
            ->from('/edit?id='.$torrent->id)
            ->post('/takeedit', [
                'id' => $torrent->id,
                'name' => 'Updated name',
                'descr' => 'Updated description',
                'type' => $categoryId,
                'file' => $replacement,
            ])
            ->assertRedirect('/edit?id='.$torrent->id)
            ->assertSessionHasErrors('file');

        $this->assertSame('original-torrent-file', file_get_contents($originalPath));

        @unlink($originalPath);
        @unlink($path);
    }

    // ─── HTTP method boundaries ─────────────────────────────────────

    public function test_edit_page_renders_for_authenticated_user(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create(['owner' => $user->id]);

        $this->withNexusCookie($user)
            ->get('/edit?id='.$torrent->id)
            ->assertStatus(200)
            ->assertSee('data-submit-once', false)
            ->assertSee('name="file"', false)
            ->assertSee('Replace torrent file', false);
    }
}
