<?php

declare(strict_types=1);

namespace App\Support;

use App\DTOs\Auth\ActorContext;
use App\Logging\SensitiveDataRedactor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Legacy file-log helpers extracted from `include/globalfunctions.php`.
 *
 * Phase 5 of the legacy migration. Mirrors `do_log()` and `getLogFile()`,
 * keeping the per-request static caches and the log-level filtering.
 */
final class Logger
{
    private static ?string $logLevel = null;

    private static ?string $appEnv = null;

    /** @var array<string, string> */
    private static array $filePaths = [];

    /**
     * @param  array<string, mixed>|null  $user
     */
    public static function write(string $log, string $level = 'info', bool $echo = false, ?array $user = null, ?string $passkey = null): void
    {
        if (self::$logLevel === null) {
            self::$logLevel = Cast::toStr(Env::get('LOG_LEVEL', 'debug'));
        }
        if (self::$appEnv === null) {
            self::$appEnv = Cast::toStr(Env::get('APP_ENV', 'production'));
        }

        $setLogLevelKey = self::logLevelIndex(self::$logLevel);
        $currentLogLevelKey = self::logLevelIndex($level);
        if ($currentLogLevelKey === false) {
            $level = 'error';
            $log = "[ERROR_LOG_LEVEL] $log";
            $currentLogLevelKey = self::logLevelIndex($level);
        }
        if ($setLogLevelKey === false || $currentLogLevelKey === false || $currentLogLevelKey < $setLogLevelKey) {
            return;
        }

        $logFile = self::filePath();
        if (($fd = @fopen($logFile, 'a')) === false) {
            $log .= "--------Can not open $logFile";
            $fd = @fopen(sys_get_temp_dir().'/nexus.log', 'a');
        }

        $uid = Cast::toInt($user['id'] ?? 0);
        // Deep-audit №3: this writer bypasses the Monolog pipeline, so the
        // SensitiveDataRedactor tap never sees the line. Apply the same
        // redaction inline, and never write the raw passkey: the first 8
        // chars of its sha1 still correlate one user's lines without
        // handing a live tracker credential to every log reader.
        $passkey = $passkey !== null && $passkey !== '' ? substr(sha1($passkey), 0, 8) : '';
        $log = SensitiveDataRedactor::instance()->redactString($log);

        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $nexus = RequestContext::instance();
        $content = sprintf(
            '[%s] [%s] [%s] [%s] [%s] [%s] %s.%s %s:%s %s%s%s %s%s',
            Time::millis(true),
            $nexus->getRequestId(),
            $nexus->getLogSequence(),
            sprintf('%.3f', microtime(true) - $nexus->getStartTimestamp()),
            $uid,
            $passkey,
            self::$appEnv,
            strtoupper($level),
            $backtrace[0]['file'] ?? '',
            $backtrace[0]['line'] ?? '',
            $backtrace[1]['class'] ?? '',
            $backtrace[1]['type'] ?? '',
            $backtrace[1]['function'] ?? '',
            $log,
            PHP_EOL
        );
        if (is_resource($fd)) {
            fwrite($fd, $content);
            fclose($fd);
        }
        if ($echo) {
            echo $content.PHP_EOL;
        }
        $nexus->incrementLogSequence();
    }

    /**
     * Write a log line, resolving the current user/passkey from the
     * legacy or Laravel request context. Mirrors the legacy `do_log()`.
     */
    public static function writeWithContext(string $log, string $level = 'info', bool $echo = false): void
    {
        $user = null;
        $passkey = '';

        if (RuntimeContext::instance()->isLegacy()) {
            $actor = ActorContext::current();
            $curUser = $actor->user?->toLegacyArray();
            if (! empty($curUser)) {
                $user = $curUser;
                $passkey = Cast::toStr($actor->passkey ?? '');
            }
            if ($passkey === '') {
                $passkey = Cast::toStr(request()->input('passkey') ?? request()->input('authkey') ?? '');
            }
        } else {
            try {
                $authUser = Auth::user();
                if ($authUser instanceof Model) {
                    $user = $authUser->getAttributes();
                    $passkey = Cast::toStr($authUser->getAttribute('passkey') ?? '');
                }
            } catch (\Throwable $exception) {
                $passkey = '!NO_AUTH';
            }
        }

        self::write($log, $level, $echo, $user, $passkey);
    }

    public static function filePath(string $append = ''): string
    {
        if (isset(self::$filePaths[$append])) {
            return self::$filePaths[$append];
        }

        $std = ['php://stdout', 'php://stderr'];

        $path = getenv('NEXUS_LOG_DIR', true);
        if (in_array($path, $std, true)) {
            return self::$filePaths[$append] = $path;
        }

        $fromEnv = true;
        if ($path === false) {
            $fromEnv = false;
            $path = sys_get_temp_dir();
        }

        /** @var string|null $logFileFromDotEnv */
        $logFileFromDotEnv = Env::get('LOG_FILE');
        if (! $fromEnv && $logFileFromDotEnv && in_array($logFileFromDotEnv, $std, true)) {
            return self::$filePaths[$append] = $logFileFromDotEnv;
        }

        $logFile = rtrim($path, '/').'/nexus.log';
        if (! $fromEnv && $logFileFromDotEnv) {
            $logFile = $logFileFromDotEnv;
        }

        $lastDotPos = strrpos($logFile, '.');
        if ($lastDotPos !== false) {
            $prefix = substr($logFile, 0, $lastDotPos);
            $suffix = substr($logFile, $lastDotPos);
        } else {
            $prefix = $logFile;
            $suffix = '';
        }

        $name = $prefix;
        if ($append !== '') {
            $name .= "-$append";
        }

        if (Environment::isConsole()) {
            $scriptUserInfo = posix_getpwuid(posix_getuid());
            $scriptUserName = is_array($scriptUserInfo) ? $scriptUserInfo['name'] : 'unknown';
            $name .= sprintf('-cli-%s', $scriptUserName);
        }

        $name .= '-'.date('Y-m-d');

        return self::$filePaths[$append] = $name.$suffix;
    }

    /**
     * Map a log-level string to its numeric severity, or false when unknown.
     */
    private static function logLevelIndex(string $level): int|false
    {
        return match ($level) {
            'debug' => 0,
            'info' => 1,
            'notice' => 2,
            'warning' => 3,
            'error' => 4,
            'critical' => 5,
            'alert' => 6,
            'emergency' => 7,
            default => false,
        };
    }
}
