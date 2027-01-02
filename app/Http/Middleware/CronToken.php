<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Cast;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protect the /cron endpoint from unauthenticated external access.
 *
 * The cron endpoint triggers cleanup tasks and must not be callable by
 * arbitrary visitors. Access is granted when either:
 *  1. The request comes from loopback (127.0.0.1 / ::1), or
 *  2. The request carries a valid `token` query parameter matching
 *     the `CRON_TOKEN` environment variable.
 *
 * If `CRON_TOKEN` is not set (empty), only loopback requests are allowed.
 */
final class CronToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isLoopback($request)) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        $expectedToken = Cast::toStr(config('app.cron_token', ''));

        if ($expectedToken !== '') {
            $providedToken = Cast::toStr($request->header('X-Cron-Token', ''));
            if ($providedToken === '') {
                $providedToken = Cast::toStr($request->query('token', ''));
            }

            if ($providedToken !== '' && hash_equals($expectedToken, $providedToken)) {
                /** @var Response $response */
                $response = $next($request);

                return $response;
            }
        }

        return response('Forbidden', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function isLoopback(Request $request): bool
    {
        // Use REMOTE_ADDR directly — not the request's resolved IP,
        // which may be influenced by X-Forwarded-For from a trusted
        // proxy. The cron endpoint must only be accessible from the
        // actual loopback interface (local scheduler) without a token.
        $ip = Cast::toStr($request->server->get('REMOTE_ADDR') ?? '');

        return $ip === '127.0.0.1' || $ip === '::1';
    }
}
