<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\CleanupServiceInterface;
use App\Http\Requests\CleanupRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SystemMaintenanceController extends BasePageController
{
    public function __construct(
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
