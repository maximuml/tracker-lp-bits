<?php

declare(strict_types=1);

namespace App\Contracts;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

interface ForumModerationServiceInterface
{
    public function moveTopic(Request $request): RedirectResponse;

    public function deleteTopic(Request $request): RedirectResponse;

    public function deletePost(Request $request): RedirectResponse;

    public function setLocked(Request $request): RedirectResponse;

    public function highlightTopic(Request $request): RedirectResponse;

    public function setSticky(Request $request): RedirectResponse;
}
