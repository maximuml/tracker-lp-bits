<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\ForumPostingServiceInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Recording posting-service double for forum dispatcher/boundary tests.
 * Posting behaviour stays covered by the dedicated posting test classes.
 */
final class FakeForumPostingService implements ForumPostingServiceInterface
{
    private int $handlePostCalls = 0;

    private ?Request $lastRequest = null;

    public function handlePost(Request $request): RedirectResponse
    {
        $this->handlePostCalls++;
        $this->lastRequest = $request;

        return new RedirectResponse('/forums?fake-post=1');
    }

    public function handlePostCalls(): int
    {
        return $this->handlePostCalls;
    }

    public function lastRequest(): ?Request
    {
        return $this->lastRequest;
    }
}
