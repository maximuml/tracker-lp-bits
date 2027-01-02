<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\DTOs\Auth\ActorContext;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rebuild the actor after token authentication.
 *
 * The router constructs the controller while collecting its middleware,
 * before auth:sanctum runs, so a constructor-injected ActorContext would
 * stay a guest for the whole request.
 */
final class RefreshActorContext
{
    public function __construct(private readonly Container $container) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->container->forgetInstance(ActorContext::class);
        $request->route()?->flushController();

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
