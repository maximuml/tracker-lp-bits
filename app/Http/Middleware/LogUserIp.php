<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Repositories\IpLogRepository;
use App\Support\Environment;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LogUserIp
{
    public function __construct(
        private readonly IpLogRepository $ipLogRepository,
    ) {}

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        if (Environment::isTesting()) {
            return $response;
        }
        $user = $request->user();
        if ($user) {
            $this->ipLogRepository->saveToCache($user->id);
        }

        return $response;
    }
}
