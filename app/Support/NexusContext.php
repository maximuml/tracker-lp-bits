<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Per-request value object that holds all legacy runtime state.
 *
 * The context is populated from a Laravel Request and then read by the
 * SupportContext facade and legacy helpers. No PHP superglobals or $GLOBALS
 * are used after the initial Request capture.
 */
final class NexusContext
{
    /**
     * Request-scoped singleton accessor — binds a fresh context on first
     * use so every caller shares one instance for the request lifetime.
     */
    public static function instance(): self
    {
        if (! app()->bound(self::class)) {
            app()->instance(self::class, new self);
        }

        return app(self::class);
    }

    /**
     * Discard the current context (request boundary / test reset).
     */
    public static function reset(): void
    {
        app()->instance(self::class, new self);
    }

    public ?Request $laravelRequest = null;

    /** @var array<string, mixed>|null */
    public ?array $user = null;

    /** @var array<string, mixed> */
    public array $server = [];

    /** @var array<string, mixed> */
    public array $cookie = [];

    /** @var array<string, mixed> */
    public array $get = [];

    /** @var array<string, mixed> */
    public array $userUpdateSet = [];

    public string $langDir = '';

    public string $keyShortcutScript = '';

    public string $menuHtml = '';

    public string $menuSelected = '';

    /** @var array<string, mixed>|null */
    public ?array $viewSettings = null;

    public function setFromRequest(Request $request): void
    {
        $this->laravelRequest = $request;
        /** @var array<string, mixed> $serverBag */
        $serverBag = $request->server->all();
        /** @var array<string, mixed> $cookieBag */
        $cookieBag = $request->cookies->all();
        /** @var array<string, mixed> $queryBag */
        $queryBag = $request->query->all();
        $this->server = $serverBag;
        $this->cookie = $cookieBag;
        $this->get = $queryBag;

    }

    /** @param array<string, mixed>|null $user */
    public function setUser(?array $user): void
    {
        $this->user = $user;
    }

    /** @return array<string, mixed>|null */
    public function getUser(): ?array
    {
        return $this->user;
    }

    /** @return array<string, mixed> */
    public function &getUserUpdateSet(): array
    {
        return $this->userUpdateSet;
    }

    public function addUserUpdate(string $key, mixed $value): void
    {
        $this->userUpdateSet[$key] = $value;
    }

    public function getServerValue(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->server)) {
            return $this->server[$key];
        }

        if ($this->laravelRequest !== null) {
            $value = $this->laravelRequest->server->get($key);
            if ($value !== null) {
                return $value;
            }
        }

        return $default;
    }

    public function getCookieValue(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, $this->cookie)) {
            $value = $this->cookie[$key];
        } elseif ($this->laravelRequest !== null) {
            $value = $this->laravelRequest->cookies->get($key);
        } else {
            $value = $default;
        }

        if (! isset($value)) {
            $value = $default;
        }

        return is_string($value) || $value === null ? $value : Cast::toStr($value);
    }

    public function getQuery(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->get)) {
            return $this->get[$key];
        }

        if ($this->laravelRequest !== null) {
            return $this->laravelRequest->query($key, $default);
        }

        return $default;
    }
}
