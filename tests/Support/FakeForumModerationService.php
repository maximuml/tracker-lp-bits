<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\ForumModerationServiceInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Recording moderation-service double for forum dispatcher/boundary tests.
 * Moderation behaviour stays covered by the dedicated moderation tests.
 */
final class FakeForumModerationService implements ForumModerationServiceInterface
{
    /** @var list<string> */
    private array $calls = [];

    public function moveTopic(Request $request): RedirectResponse
    {
        return $this->handled('moveTopic');
    }

    public function deleteTopic(Request $request): RedirectResponse
    {
        return $this->handled('deleteTopic');
    }

    public function deletePost(Request $request): RedirectResponse
    {
        return $this->handled('deletePost');
    }

    public function setLocked(Request $request): RedirectResponse
    {
        return $this->handled('setLocked');
    }

    public function highlightTopic(Request $request): RedirectResponse
    {
        return $this->handled('highlightTopic');
    }

    public function setSticky(Request $request): RedirectResponse
    {
        return $this->handled('setSticky');
    }

    /** @return list<string> */
    public function calls(): array
    {
        return $this->calls;
    }

    private function handled(string $method): RedirectResponse
    {
        $this->calls[] = $method;

        return new RedirectResponse('/forums?fake-moderation='.$method);
    }
}
