<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Cast;
use App\Support\RedisGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests as BaseThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class ThrottleRequests extends BaseThrottleRequests
{
    /**
     * Degraded-mode ceiling per IP+path while Redis is down: loose enough
     * for a human retrying a form, tight enough to keep brute force and
     * credential stuffing uneconomical when the real limiters are off.
     */
    private const FALLBACK_MAX_ATTEMPTS = 10;

    private const FALLBACK_DECAY_SECONDS = 120;

    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        /** @var Request $request */
        if (config('nexus.rate_limiting') === false) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        // Redis down: the RateLimiter store is bound at boot to whatever
        // cache.default was then, so a mid-request degraded-mode swap
        // cannot reach it. Falling fully open would switch off every
        // login/signup/recover limit for the whole outage — apply a
        // file-backed ceiling instead.
        if (! RedisGuard::available()) {
            return $this->handleFallback($request, $next);
        }

        // Forward the exact arguments: the parent distinguishes named
        // limiters (throttle:name → 3 args) from inline ones
        // (throttle:60,1 → 4 args) via func_num_args().
        try {
            return parent::handle(...func_get_args()); // @phpstan-ignore argument.type (spread func_get_args передаёт mixed; точные аргументы проверяет родитель)
        } catch (\Throwable $e) {
            if (! RedisGuard::isConnectivityFailure($e)) {
                throw $e;
            }
            RedisGuard::markDown();

            return $this->handleFallback($request, $next);
        }
    }

    private function handleFallback(Request $request, Closure $next): Response
    {
        $store = Cache::store('file');
        $key = 'throttle_fallback:'.sha1((string) $request->ip().'|'.$request->path());
        $attempts = Cast::toInt($store->get($key, 0));
        if ($attempts >= self::FALLBACK_MAX_ATTEMPTS) {
            return response('Too Many Requests', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $store->put($key, $attempts + 1, self::FALLBACK_DECAY_SECONDS);

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
