<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Http\Responses\ProblemDetails;
use App\Support\Api;
use App\Support\Logger;
use App\Support\PageResponses;
use App\Support\SafeExceptionMessage;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\UnauthorizedException;
use Illuminate\Validation\ValidationException;
use Illuminate\View\ViewException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
        // Legacy credential-equivalent fields: plaintext or password-derived
        // hashes must never round-trip into flashed input.
        'oldpassword',
        'passagain',
        'chpassword',
        'wantpassword',
        'response',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        // The legacyPasskeyFallback POST catch-all claims every unclaimed
        // path, so a GET to a missing page surfaces as a 405. When no real
        // route matches the path for any method, answer 404 instead; a
        // wrong-method hit on an existing route keeps its 405. Registered
        // before the console early-return so tests exercise it too.
        $this->renderable(function (MethodNotAllowedHttpException $e, Request $request) {
            foreach (Route::getRoutes()->getRoutes() as $route) {
                if ($route->getName() === 'legacyPasskeyFallback') {
                    continue;
                }
                if ($route->matches($request, false)) {
                    return null;
                }
            }

            return $this->prepareResponse($request, new NotFoundHttpException('', $e));
        });

        if ($this->container->runningInConsole()) {
            return;
        }
        $request = request();
        $permissionDenied = function (InsufficientPermissionException $e) use ($request) {
            if ($request->expectsJson()) {
                if ($this->isApiRoute($request)) {
                    return ProblemDetails::forbidden($e->getMessage(), $request->path())->toResponse();
                }

                return response()->json(Api::failWithContext($e->getMessage(), []), 403);
            }
            try {
                PageResponses::permissionDenied();
            } catch (HttpResponseException $hre) {
                return $hre->getResponse();
            }
        };
        $this->renderable(function (InsufficientPermissionException $e) use ($permissionDenied) {
            return $permissionDenied($e);
        });
        $this->renderable(function (ViewException $e) use ($permissionDenied) {
            $previous = $e->getPrevious();
            while ($previous instanceof ViewException && $previous->getPrevious() !== null) {
                $previous = $previous->getPrevious();
            }
            if ($previous instanceof InsufficientPermissionException) {
                return $permissionDenied($previous);
            }

            return null;
        });

        // Other Only handle in json request
        if (! $request->expectsJson() && ! $request->ajax()) {
            $this->renderable(function (NexusException $e) {
                return redirect(url('/error?error='.urlencode($e->getMessage())));
            });

            return;
        }

        $this->renderable(function (AuthenticationException $e) use ($request) {
            if ($this->isApiRoute($request)) {
                return ProblemDetails::unauthorized($e->getMessage(), $request->path())->toResponse();
            }

            return response()->json(Api::failWithContext($e->getMessage(), ['guards' => $e->guards()]), 401);
        });

        $this->renderable(function (UnauthorizedException $e) use ($request) {
            if ($this->isApiRoute($request)) {
                return ProblemDetails::forbidden($e->getMessage(), $request->path())->toResponse();
            }

            return response()->json(Api::failWithContext($e->getMessage(), []), 403);
        });

        $this->renderable(function (ValidationException $exception) use ($request) {
            /** @var array<string, array<int, string>> $errors */
            $errors = $exception->errors();
            $msg = (string) Arr::first(array_merge(...array_values($errors)));

            if ($this->isApiRoute($request)) {
                return ProblemDetails::validation($errors, $request->path())->toResponse();
            }

            return response()->json(Api::failWithContext($msg, $errors));
        });

        $this->renderable(function (NotFoundHttpException $e) use ($request) {
            if ($e->getPrevious() && $e->getPrevious() instanceof ModelNotFoundException) {
                $exception = $e->getPrevious();
                Logger::writeWithContext((string) sprintf('NotFoundHttpException: %s, trace: %s', $exception->getMessage(), $exception->getTraceAsString()), (string) 'error', (bool) false);

                if ($this->isApiRoute($request)) {
                    return ProblemDetails::notFound($exception->getMessage(), $request->path())->toResponse();
                }

                return response()->json(Api::failWithContext($exception->getMessage(), []));
            }
        });

        $this->renderable(function (SettingsValidationException $e) use ($request) {
            if ($this->isApiRoute($request)) {
                return ProblemDetails::validation(
                    ['errors' => $e->getErrors()],
                    $request->path(),
                )->toResponse();
            }

            return response()->json(
                Api::failWithContext($e->getMessage(), ['errors' => $e->getErrors()]),
                $e->getStatusCode(),
            );
        });
    }

    /**
     * Determine if the request is targeting an API route (api/v1 or api).
     */
    private function isApiRoute(Request $request): bool
    {
        return $request->is('api/*') || $request->is('api/v1/*');
    }

    /**
     * Prepare a JSON response for the given exception.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    protected function prepareJsonResponse($request, Throwable $e)
    {
        $httpStatusCode = $this->getHttpStatusCode($e);
        $msg = $httpStatusCode >= 500 && ! $e instanceof HttpExceptionInterface
            ? 'Internal error'
            : (SafeExceptionMessage::message($e) ?: class_basename($e));
        $trace = $e->getTraceAsString();
        $data = [];
        if (config('app.debug')) {
            $data['trace'] = $trace;
        }
        if ($e instanceof \Error || $e instanceof \ErrorException) {
            Logger::writeWithContext((string) sprintf($e::class.': %s, trace: %s', $e->getMessage(), $e->getTraceAsString()), (string) 'error', (bool) false);
        }

        if ($this->isApiRoute($request)) {
            $extensions = [];
            if (config('app.debug')) {
                $extensions['trace'] = $trace;
            }

            $problem = new ProblemDetails(
                status: $httpStatusCode,
                title: $httpStatusCode >= 500 ? 'Internal Server Error' : class_basename($e),
                detail: $msg,
                instance: $request->path(),
                extensions: $extensions,
            );

            return $problem->toResponse();
        }

        return new JsonResponse(
            Api::failWithContext($msg, $data),
            $httpStatusCode,
            $e instanceof HttpExceptionInterface ? $e->getHeaders() : [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );
    }

    protected function getHttpStatusCode(Throwable $e): int
    {
        if ($e instanceof HttpExceptionInterface) {
            return $e->getStatusCode();
        }

        if ($e instanceof SettingsValidationException) {
            return $e->getStatusCode();
        }

        if ($e instanceof \PDOException || $e instanceof \RedisException) {
            return 500;
        }

        if (
            $e instanceof NexusException
            || $e instanceof \InvalidArgumentException
            || $e instanceof \LogicException
            || $e instanceof \RuntimeException
        ) {
            return 200;
        }

        return 500;
    }
}
