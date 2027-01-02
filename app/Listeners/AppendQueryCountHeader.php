<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Append an X-Queries-Count header to every HTTP response.
 *
 * Uses the connection behind `NexusDB` so the count is correct whether the
 * request is handled by Laravel's DB facade or the legacy Capsule
 * connection.
 */
final class AppendQueryCountHeader
{
    public function handle(RequestHandled $event): void
    {
        /** @var string|null $connectionName */
        $connectionName = Config::get('nexus.database.default', null);
        $count = count(DB::connection($connectionName)->getQueryLog());

        $event->response->headers->set('X-Queries-Count', (string) $count);
    }
}
