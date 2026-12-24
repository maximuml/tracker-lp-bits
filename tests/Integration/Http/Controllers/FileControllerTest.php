<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Http\Controllers\FileController;
use App\Models\File;
use App\Models\Torrent;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class FileControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('files')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    public function test_index_returns_files_for_torrent(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $this->actingAs($user);
        $torrent = Torrent::factory()->create(['owner' => (int) $user->getKey()]);
        $torrentId = (int) $torrent->getKey();
        File::factory()->create(['torrent' => $torrentId, 'filename' => 'video.mkv', 'size' => 1024]);
        File::factory()->create(['torrent' => $torrentId, 'filename' => 'sub.srt', 'size' => 512]);
        $other = Torrent::factory()->create(['owner' => (int) $user->getKey()]);
        File::factory()->create(['torrent' => (int) $other->getKey(), 'filename' => 'other.mp4', 'size' => 2048]);

        $controller = app(FileController::class);
        $request = Request::create('/api/files', 'GET', ['torrent_id' => $torrentId]);
        app()->instance('request', $request);

        $result = $controller->index($request);

        $this->assertSame(0, $result['ret']);
        $this->assertCount(2, $result['data']['data']);
    }

    public function test_index_returns_empty_for_torrent_without_files(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $this->actingAs($user);
        $torrent = Torrent::factory()->create(['owner' => (int) $user->getKey()]);

        $controller = app(FileController::class);
        $request = Request::create('/api/files', 'GET', ['torrent_id' => (int) $torrent->getKey()]);
        app()->instance('request', $request);

        $result = $controller->index($request);

        $this->assertSame(0, $result['ret']);
        $this->assertSame([], $result['data']['data']);
    }
}
