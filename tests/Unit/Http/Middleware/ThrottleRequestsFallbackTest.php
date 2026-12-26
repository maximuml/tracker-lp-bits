<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\ThrottleRequests;
use App\Support\RedisGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * D-03 regression: a Redis outage must not switch off HTTP rate limiting
 * entirely — the middleware degrades to a file-backed per-IP+path
 * ceiling instead of falling fully open.
 */
#[TestCategory(TestCategory::PURE_UNIT)]
final class ThrottleRequestsFallbackTest extends TestCase
{
    protected function tearDown(): void
    {
        RedisGuard::reset();
        parent::tearDown();
    }

    /** @return array<int, int> */
    private function runMiddleware(int $times, string $ip): array
    {
        config(['nexus.rate_limiting' => true]);
        $middleware = app(ThrottleRequests::class);
        $statuses = [];
        for ($i = 0; $i < $times; $i++) {
            $request = Request::create('/web/login', 'POST', server: ['REMOTE_ADDR' => $ip]);
            $response = $middleware->handle($request, static fn () => new Response('ok'), 'login');
            $statuses[] = $response->getStatusCode();
        }

        return $statuses;
    }

    public function test_fallback_throttles_after_ceiling_when_redis_down(): void
    {
        RedisGuard::markDown();
        $key = 'throttle_fallback:'.sha1('10.66.0.1|web/login');
        Cache::store('file')->forget($key);

        $statuses = $this->runMiddleware(12, '10.66.0.1');

        $this->assertSame(array_fill(0, 10, 200), array_slice($statuses, 0, 10));
        $this->assertSame(429, $statuses[10]);
        $this->assertSame(429, $statuses[11]);
    }

    public function test_fallback_is_scoped_per_ip(): void
    {
        RedisGuard::markDown();
        Cache::store('file')->forget('throttle_fallback:'.sha1('10.66.0.2|web/login'));

        $statuses = $this->runMiddleware(3, '10.66.0.2');

        $this->assertSame([200, 200, 200], $statuses);
    }
}
