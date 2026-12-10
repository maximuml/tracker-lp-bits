<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controllers;

use App\Contracts\CleanupServiceInterface;
use App\Http\Controllers\SystemMaintenanceController;
use App\Http\Requests\CleanupRequest;
use Illuminate\Http\Request;
use Mockery;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\TestCase;

#[TestCategory(TestCategory::PURE_UNIT, TestCategory::MUTATION)]
final class SystemMaintenanceControllerTest extends TestCase
{
    use MakesCurrentUser;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_cron_returns_response_with_trigger_cron_output(): void
    {
        app()->bind(CleanupServiceInterface::class, function () {
            return new class implements CleanupServiceInterface
            {
                public function triggerCron(): string
                {
                    return 'cron-ok';
                }

                public function runAll(bool $forceAll = false, bool $printProgress = false): string
                {
                    return '';
                }

                public function runFull(bool $forceAll = false, bool $printProgress = true): string
                {
                    return 'full-ok';
                }
            };
        });

        $controller = app(SystemMaintenanceController::class);
        $request = Request::create('/cron', 'GET');

        $response = $controller->cron($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('cron-ok', (string) $response->getContent());
        $this->assertSame('text/plain; charset=utf-8', $response->headers->get('Content-Type'));
    }

    public function test_docleanup_returns_response_with_run_full_output(): void
    {
        app()->bind(CleanupServiceInterface::class, function () {
            return new class implements CleanupServiceInterface
            {
                public function triggerCron(): string
                {
                    return 'cron-ok';
                }

                public function runAll(bool $forceAll = false, bool $printProgress = false): string
                {
                    return '';
                }

                public function runFull(bool $forceAll = false, bool $printProgress = true): string
                {
                    return $forceAll ? 'forced' : 'normal';
                }
            };
        });

        $controller = app(SystemMaintenanceController::class);
        $request = CleanupRequest::create('/web/system/cleanup', 'POST');

        $response = $controller->cleanup($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('normal', (string) $response->getContent());
        $this->assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
    }

    public function test_docleanup_passes_forceall_flag(): void
    {
        app()->bind(CleanupServiceInterface::class, function () {
            return new class implements CleanupServiceInterface
            {
                public function triggerCron(): string
                {
                    return 'cron-ok';
                }

                public function runAll(bool $forceAll = false, bool $printProgress = false): string
                {
                    return '';
                }

                public function runFull(bool $forceAll = false, bool $printProgress = true): string
                {
                    return $forceAll ? 'forced' : 'normal';
                }
            };
        });

        $controller = app(SystemMaintenanceController::class);
        $request = CleanupRequest::create('/web/system/cleanup?forceall=1', 'POST');

        $response = $controller->cleanup($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('forced', (string) $response->getContent());
    }
}
