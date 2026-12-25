<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Http\Controllers\BookmarkController;
use App\Http\Requests\BookmarkRequest;
use App\Models\Bookmark;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\BookmarkRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class BookmarkControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_store_returns_success(): void
    {
        $user = $this->makeUser();
        $torrentId = max(0, (int) $this->makeTorrent()->id);
        $bookmark = new Bookmark;
        $bookmark->id = 1;
        $bookmark->torrentid = $torrentId;
        $bookmark->userid = max(0, $user->id);

        /** @var BookmarkRepository&Mockery\MockInterface $repository */
        $repository = Mockery::mock(BookmarkRepository::class);
        $repository->shouldReceive('add')
            ->once()
            ->with(Mockery::on(fn ($u) => $u instanceof User && $u->id === $user->id), $torrentId)
            ->andReturn($bookmark);

        Auth::shouldReceive('user')->once()->andReturn($user);

        $controller = new BookmarkController($repository);
        $request = BookmarkRequest::create('/api/v1/bookmarks', 'POST', ['torrent_id' => $torrentId]);

        $result = $controller->store($request);

        $this->assertSame(0, $result['ret']);
        $this->assertArrayHasKey('data', $result);
    }

    public function test_store_throws_when_not_authenticated(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unauthenticated');

        /** @var BookmarkRepository&Mockery\MockInterface $repository */
        $repository = Mockery::mock(BookmarkRepository::class);
        $repository->shouldNotReceive('add');

        Auth::shouldReceive('user')->once()->andReturn(null);

        $controller = new BookmarkController($repository);
        $request = BookmarkRequest::create('/api/v1/bookmarks', 'POST', ['torrent_id' => 10]);

        $controller->store($request);
    }

    public function test_destroy_returns_success(): void
    {
        /** @var BookmarkRepository&Mockery\MockInterface $repository */
        $repository = Mockery::mock(BookmarkRepository::class);
        $repository->shouldReceive('remove')
            ->once()
            ->with(Mockery::on(fn ($u) => $u instanceof User && $u->id === 5), 10)
            ->andReturn(true);

        $user = new User;
        $user->id = 5;
        Auth::shouldReceive('user')->once()->andReturn($user);

        $controller = new BookmarkController($repository);
        $request = BookmarkRequest::create('/api/v1/bookmarks/10', 'DELETE', ['torrent_id' => 10]);

        $result = $controller->destroy($request);

        $this->assertSame(0, $result['ret']);
    }

    public function test_destroy_throws_when_not_authenticated(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unauthenticated');

        /** @var BookmarkRepository&Mockery\MockInterface $repository */
        $repository = Mockery::mock(BookmarkRepository::class);
        $repository->shouldNotReceive('remove');

        Auth::shouldReceive('user')->once()->andReturn(null);

        $controller = new BookmarkController($repository);
        $request = BookmarkRequest::create('/api/v1/bookmarks/10', 'DELETE', ['torrent_id' => 10]);

        $controller->destroy($request);
    }

    /** @param array<string, mixed> $attributes */
    private function makeUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $this->assertInstanceOf(User::class, $user);

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function makeTorrent(?User $owner = null, array $attributes = []): Torrent
    {
        $torrent = Torrent::factory()->owner($owner ?? $this->makeUser())->create($attributes);
        $this->assertInstanceOf(Torrent::class, $torrent);

        return $torrent;
    }
}
