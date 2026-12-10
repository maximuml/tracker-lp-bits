<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\CleanupServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Http\Requests\CleanupRequest;
use App\Support\Config\SiteConfig;
use App\Support\Email;
use App\Support\Mail;
use App\Support\UserDisplay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class SystemMaintenanceController extends BasePageController
{
    public function __construct(
        private readonly ActorContext $actor,
        private readonly CleanupServiceInterface $cleanupService,
    ) {}

    public function cleanup(CleanupRequest $request): Response
    {

        return \response(
            $this->cleanupService->runFull($request->boolean('forceall'), true),
            200,
            ['Content-Type' => 'text/html; charset=utf-8']
        );

    }

    public function cron(Request $request): Response
    {

        return \response(
            $this->cleanupService->triggerCron(),
            200,
            ['Content-Type' => 'text/plain; charset=utf-8']
        );

    }
}
