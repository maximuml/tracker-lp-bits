<?php

declare(strict_types=1);

namespace App\Contracts;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

interface ForumPostingServiceInterface
{
    public function handlePost(Request $request): RedirectResponse;
}
