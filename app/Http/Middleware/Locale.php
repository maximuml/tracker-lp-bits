<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Config\SiteConfig;
use App\Support\RequestContext;
use App\Support\RequestValues;
use App\Support\RuntimeContext;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;

class Locale
{
    /** @var array<string, string> */
    public static array $languageMaps = [
        'en' => 'en',
    ];

    public function __construct(private readonly RequestContext $requestContext) {}

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();
        // No per-request logging here: locale resolution runs on every
        // HTTP request and the lines carried no diagnostic value.
        $locale = $user ? $user->locale : self::getLocaleFromCookie();
        App::setLocale($locale);
        Carbon::setLocale($locale);

        /** @var Response $response */
        /** @var \Symfony\Component\HttpFoundation\Response $response */
        $response = $next($request);
        if ($response instanceof Response || $response instanceof JsonResponse) {
            $response->header('X-Request-Id', $this->requestContext->getRequestId())->header('X-Nexusphp-Version', VERSION_NUMBER);
        }

        return $response;
    }

    public static function getLocaleFromCookie(): string
    {
        $runtime = RuntimeContext::instance();
        if ($runtime->isLegacy()) {
            $lang = $runtime->isTracker() ? null : \App\Support\Locale::folderFromCookie(RequestValues::cookieValue('c_lang_folder', ''), (bool) false);
        } else {
            $lang = Cookie::get('c_lang_folder');
        }
        $lang = $lang ?: 'en';

        return self::$languageMaps[$lang] ?? 'en';
    }

    public static function getDefault(): string
    {
        $defaultLang = SiteConfig::current()->main->defaultLang();

        return self::$languageMaps[$defaultLang] ?? 'en';
    }
}
