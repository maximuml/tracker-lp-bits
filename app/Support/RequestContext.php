<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

final class RequestContext
{
    private string $requestId;

    private int $logSequence = 0;

    private int $dbQueryCount = 0;

    private float $startTimestamp;

    private string $script;

    private string $platform;

    const PLATFORM_ADMIN = 'admin';

    private function __construct() {}

    private function __clone() {}

    /**
     * Build a booted context — invoked by the scoped container binding,
     * so the instance lives exactly one request/job cycle.
     */
    public static function create(): self
    {
        $instance = new self;
        $instance->setStartTimestamp();
        $instance->setRequestId();
        $instance->setScript();
        $instance->setPlatform();

        return $instance;
    }

    public static function instance(): self
    {
        if (! app()->bound(self::class)) {
            app()->instance(self::class, self::create());
        }

        return app(self::class);
    }

    public function getRequestId(): string
    {
        return $this->requestId;
    }

    public function getStartTimestamp(): float
    {
        return $this->startTimestamp;
    }

    public function getScript(): string
    {
        return $this->script;
    }

    public function getLogSequence(): int
    {
        return $this->logSequence;
    }

    public function isPlatformAdmin(): bool
    {
        return $this->platform == self::PLATFORM_ADMIN;
    }

    public function incrementLogSequence(): void
    {
        $this->logSequence++;
    }

    public function incrementDbQueryCount(): void
    {
        $this->dbQueryCount++;
    }

    public function getDbQueryCount(): int
    {
        return $this->dbQueryCount;
    }

    private function getFirst(?string $result): string
    {
        if ($result === null || $result === '') {
            return '';
        }

        if (str_contains($result, ',')) {
            return strstr($result, ',', true) ?: '';
        }

        return $result;
    }

    public function getRequestSchema(): string
    {
        $request = $this->requestOrNull();
        if ($request !== null) {
            // Trust-aware: X-Forwarded-Proto is honored only when the client
            // is a configured trusted proxy, so an attacker cannot flip the
            // scheme by sending the header directly.
            return $request->getScheme();
        }

        $schema = $this->retrieveFromServer(['HTTP_X_FORWARDED_PROTO', 'REQUEST_SCHEME', 'HTTP_SCHEME']);
        if (empty($schema)) {
            $https = $this->retrieveFromServer(['HTTPS']);
            if ($https == 'on') {
                $schema = 'https';
            }
        }

        return $this->getFirst(is_string($schema) ? $schema : null);
    }

    public function getRequestHost(): string
    {
        $request = $this->requestOrNull();
        if ($request !== null) {
            try {
                // host[:port], honoring X-Forwarded-Host only for trusted
                // proxies — a client-sent header alone no longer wins.
                return $request->getHttpHost();
            } catch (SuspiciousOperationException) {
                return '';
            }
        }

        $host = $this->retrieveFromServer(['HTTP_X_FORWARDED_HOST', 'HTTP_HOST', 'host'], true);

        return $this->getFirst(Cast::toStr($host));
    }

    /** @param  array<int, string>  $fields */
    private function retrieveFromServer(array $fields, bool $includeHeader = false): mixed
    {
        $request = $this->requestOrNull();

        foreach ($fields as $field) {
            if ($request !== null) {
                $result = $request->server($field);
                if ($result !== null && $result !== '') {
                    return $result;
                }

                if ($includeHeader) {
                    $result = $request->header($this->fieldToHeaderName($field));
                    if ($result !== null && $result !== '') {
                        return $result;
                    }
                }
            } else {
                $result = Request::capture()->server->get($field);
                if ($result !== null && $result !== '') {
                    return $result;
                }

                if ($includeHeader) {
                    $result = $this->headerFromServer($this->fieldToHeaderName($field));
                    if ($result !== null && $result !== '') {
                        return $result;
                    }
                }
            }
        }

        return null;
    }

    private function requestOrNull(): ?Request
    {
        $container = Container::getInstance();
        if (! $container->bound('request')) {
            return null;
        }

        /** @var Request $request */
        $request = $container->make('request');

        return $request;
    }

    private function fieldToHeaderName(string $field): string
    {
        if (str_starts_with($field, 'HTTP_')) {
            $field = substr($field, 5);
        }

        return str_replace('_', '-', strtolower($field));
    }

    private function headerFromServer(string $headerName): ?string
    {
        $serverBag = Request::capture()->server;
        $serverName = 'HTTP_'.str_replace('-', '_', strtoupper($headerName));
        $value = $serverBag->get($serverName);
        if (is_string($value)) {
            return $value;
        }

        $serverName = str_replace('-', '_', strtoupper($headerName));
        if (in_array($serverName, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
            $value = $serverBag->get($serverName);
            if (is_string($value)) {
                return $value;
            }
        }

        return null;
    }

    public function isAjax(): bool
    {
        if ($this->getScript() == 'ajax') {
            return true;
        }
        $ajax = $this->retrieveFromServer(['HTTP_X_REQUESTED_WITH'], true);
        if (! empty($ajax) && strtolower(Cast::toStr($ajax)) == 'xmlhttprequest') {
            return true;
        }
        $json = $this->retrieveFromServer(['HTTP_ACCEPT'], true);
        if (! empty($json) && strtolower(Cast::toStr($json)) == 'application/json') {
            return true;
        }

        return false;
    }

    private function generateRequestId(): string
    {
        $request = $this->requestOrNull();
        $serverBag = $request !== null ? $request->server : Request::capture()->server;
        /** @var string $scriptFilename */
        $scriptFilename = $serverBag->get('SCRIPT_FILENAME', '');
        $argv = $serverBag->get('argv', []);
        if (! is_array($argv)) {
            $argv = [$argv];
        }
        /** @var array<int, string> $argv */
        $prefix = $scriptFilename.implode('', $argv);
        $prefix = substr(md5($prefix), 0, 4);
        // 4 + 23 = 27 characters, after replace '.', 26
        $requestId = str_replace('.', '', uniqid($prefix, true));
        $requestId .= bin2hex(random_bytes(3));

        return $requestId;
    }

    public static function boot(): void
    {
        app()->instance(self::class, self::create());
    }

    public static function flush(): void
    {
        app()->forgetInstance(self::class);
    }

    private function setRequestId(): void
    {
        $requestId = $this->retrieveFromServer(['HTTP_X_REQUEST_ID', 'REQUEST_ID', 'Request-Id', 'request-id'], true);
        if (empty($requestId)) {
            $requestId = $this->generateRequestId();
        }
        $this->requestId = Cast::toStr($requestId);
    }

    private function setScript(): void
    {
        $script = Cast::toStr($this->retrieveFromServer(['LEGACY_PAGE_SCRIPT']));
        if ($script === '') {
            $script = Cast::toStr($this->retrieveFromServer(['SCRIPT_FILENAME', 'SCRIPT_NAME', 'Script', 'script'], true));
            if (str_contains($script, '.')) {
                $script = strstr(basename($script), '.', true);
            }
        }
        $this->script = Cast::toStr($script);
    }

    private function setStartTimestamp(): void
    {
        $this->startTimestamp = microtime(true);
    }

    private function setPlatform(): void
    {
        $this->platform = Cast::toStr($this->retrieveFromServer(['HTTP_PLATFORM', 'Platform', 'platform'], true));
    }
}
