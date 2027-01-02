<?php

declare(strict_types=1);

namespace App\Support;

use GeoIp2\Database\Reader;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * IP helpers extracted from `include/functions.php`.
 *
 * Phase 5 of the legacy migration.
 * The legacy procedural helper
 *
 *   - `get_ip_location_from_geoip($ip)`
 *
 * collapses into the static methods below. The legacy functions now
 * proxy here.
 */
final class Network
{
    /** @var array<int, string>|null */
    private static ?array $trustedProxies = null;

    /**
     * Legacy `validip()` check. IPv6 addresses are considered valid,
     * IPv4 addresses must not fall inside the legacy reserved IANA ranges.
     */
    public static function isValid(?string $ip): bool
    {
        $ip = (string) $ip;
        if (! ip2long($ip)) {
            return true;
        }
        if (! empty($ip) && $ip == long2ip(ip2long($ip))) {
            $reservedIps = [
                ['192.0.2.0', '192.0.2.255'],
                ['192.168.0.0', '192.168.255.255'],
                ['255.255.255.0', '255.255.255.255'],
            ];
            $ipLong = ip2long($ip);
            foreach ($reservedIps as $r) {
                $min = ip2long($r[0]);
                $max = ip2long($r[1]);
                if ($ipLong >= $min && $ipLong <= $max) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Legacy `getip()` resolver. Only trusts `X-Forwarded-For` and
     * `Client-Ip` headers when the direct peer (`REMOTE_ADDR`) is a
     * configured trusted proxy. The forwarded chain is walked from right
     * to left, skipping trusted proxies, so that a client cannot inject
     * an arbitrary leftmost address. This matches Symfony/Laravel's
     * `Request::ip()` behaviour.
     */
    public static function clientIp(bool $real = true): string
    {
        $remoteAddr = self::serverVar('REMOTE_ADDR');
        $trusted = self::getTrustedProxies();

        if (! self::isIpTrusted($remoteAddr, $trusted)) {
            return self::normalizeIp($remoteAddr, $real);
        }

        $chainTrusted = self::getChainTrustedProxies($remoteAddr, $trusted);

        if ($forwarded = self::serverVar('HTTP_X_FORWARDED_FOR')) {
            $ip = self::resolveForwardedClientIp($forwarded, $real, $chainTrusted) ?? $remoteAddr;
        } elseif (($client = self::serverVar('HTTP_CLIENT_IP')) && self::isValidIpFormat($client) && ! self::isIpTrusted($client, $chainTrusted)) {
            $ip = $client;
        } else {
            $ip = $remoteAddr;
        }

        return self::normalizeIp($ip, $real);
    }

    private static function normalizeIp(string $ip, bool $real): string
    {
        $ip = trim($ip, ',');
        if ($real && str_contains($ip, ',')) {
            return (string) strstr($ip, ',', true);
        }

        return $ip;
    }

    /**
     * Override the configured trusted proxies. Intended for unit tests.
     *
     * @param  array<int, string>|null  $proxies
     */
    public static function setTrustedProxies(?array $proxies): void
    {
        self::$trustedProxies = $proxies;
    }

    /**
     * @return array<int, string>
     */
    private static function getTrustedProxies(): array
    {
        if (self::$trustedProxies !== null) {
            return self::$trustedProxies;
        }

        $config = Env::get('TRUSTED_PROXIES', '');
        if ($config === '*') {
            return ['*'];
        }

        return array_values(array_filter(array_map('trim', explode(',', Cast::toStr($config)))));
    }

    /**
     * @param  array<int, string>  $trusted
     */
    private static function isIpTrusted(string $ip, array $trusted): bool
    {
        if ($ip === '') {
            return false;
        }

        if ($trusted === ['*']) {
            return true;
        }

        if ($trusted === []) {
            return false;
        }

        return IpUtils::checkIp($ip, $trusted);
    }

    /**
     * @param  array<int, string>  $trusted
     * @return array<int, string>
     */
    private static function getChainTrustedProxies(string $remoteAddr, array $trusted): array
    {
        if ($trusted === ['*'] && $remoteAddr !== '') {
            // Trust only the direct peer; the chain beyond it must still be
            // inspected to discard any entries added by that proxy.
            return [$remoteAddr];
        }

        return $trusted;
    }

    /**
     * @param  array<int, string>  $trusted
     */
    private static function resolveForwardedClientIp(string $forwarded, bool $real, array $trusted): ?string
    {
        $ips = array_map('trim', explode(',', $forwarded));

        for ($i = count($ips) - 1; $i >= 0; $i--) {
            $candidate = $ips[$i];
            if ($candidate === '') {
                continue;
            }

            // Reject malformed chain entries rather than skipping them; skipping
            // could allow an attacker-controlled entry further left to be chosen.
            if (! self::isValidIpFormat($candidate)) {
                return null;
            }

            if (self::isIpTrusted($candidate, $trusted)) {
                continue;
            }

            if ($real) {
                return $candidate;
            }

            return $forwarded;
        }

        return null;
    }

    private static function isValidIpFormat(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    private static function serverVar(string $key): string
    {
        $value = RequestValues::serverValue($key);
        if ($value === '') {
            $env = getenv($key);
            $value = is_string($env) ? $env : '';
        }

        return $value;
    }

    /**
     * Legacy `isIPV4()` / `isIPV6()` checks using `filter_var()`.
     */
    public static function isIpv4(?string $ip): bool
    {
        return (bool) filter_var((string) $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
    }

    public static function isIpv6(?string $ip): bool
    {
        return (bool) filter_var((string) $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
    }

    /**
     * Legacy IPv4 format check used by the signup / invite flows.
     *
     * Returns `1` for a valid dotted-quad IPv4, `0` or `false` otherwise,
     * matching the legacy `preg_match()` return value.
     */
    public static function isValidIpv4Format(string $ip): int|false
    {
        $pattern = '/\b(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.'
            .'(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.'
            .'(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.'
            .'(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\b/';

        return preg_match($pattern, $ip);
    }

    /**
     * Build the two-line IP-location label drained out of
     * get_ip_location(): the resolved geo name (or a fallback "unknown"
     * label) plus the formatted "user IP" line.
     *
     * @return array{0:string,1:string}
     */
    public static function ipLocationLabels(
        ?string $geoName,
        string $ip,
        string $unknownLabel,
        string $ipLabelPrefix,
    ): array {
        return [
            ($geoName !== null && $geoName !== '') ? $geoName : $unknownLabel,
            $ipLabelPrefix.':&nbsp;'.trim($ip, ','),
        ];
    }

    /**
     * Resolve GeoIP2 data for an IP address.
     *
     * Mirrors `get_ip_location_from_geoip()`. The result is cached for
     * 10 days via `Cache::remember()`. Returns `false` when the GeoIP2
     * database is missing/unreadable.
     *
     * @return array<string, mixed>|false
     */
    public static function geoIpInfo(string $ip): array|false
    {
        // `memo` layers a per-request array cache over the Redis store —
        // listing pages repeat the same IP many times without paying a
        // Redis roundtrip per row.
        $locationInfo = Cache::memo()->remember("locations_{$ip}", 864000, function () use ($ip) {
            $lang = Locale::folderFromCookie(RequestValues::cookieValue('c_lang_folder', ''), (bool) false);
            $langMap = [
                'chs' => 'zh-CN',
                'cht' => 'zh-CN',
                'en' => 'en',
            ];
            $locale = $langMap[$lang] ?? $lang;
            $info = [
                'ip' => $ip,
                'version' => '',
                'country' => '',
                'city' => '',
                'country_en' => '',
                'city_en' => '',
                'continent_en' => '',
            ];

            try {
                $database = Env::get('GEOIP2_DATABASE', null);
                if (empty($database)) {
                    Logger::writeWithContext('no geoip2 database.');

                    return false;
                }
                /** @var string $database */
                if (! is_readable($database)) {
                    Logger::writeWithContext("geoip2 database: $database is not readable.");

                    return false;
                }

                $reader = new Reader($database);
                $record = $reader->city($ip);
                $countryName = $record->country->names[$locale] ?? $record->country->names['en'] ?? '';
                $cityName = $record->city->names[$locale] ?? $record->city->names['en'] ?? '';
                $continentName = $record->continent->names[$locale] ?? $record->continent->names['en'] ?? '';

                if (self::isIpv4($ip)) {
                    $info['version'] = 4;
                } elseif (self::isIpv6($ip)) {
                    $info['version'] = 6;
                }

                $info['country'] = $countryName;
                $info['country_en'] = $record->country->names['en'] ?? '';
                $info['city'] = $cityName;
                $info['city_en'] = $record->city->names['en'] ?? '';
                $info['continent'] = $continentName;
                $info['continent_en'] = $record->continent->names['en'] ?? '';
            } catch (\Exception $exception) {
                Logger::writeWithContext($exception->getMessage().', trace: '.$exception->getTraceAsString(), 'error');
            }

            return $info;
        });

        Logger::writeWithContext('ip: '.$ip.', result: '.Json::encode($locationInfo));

        if ($locationInfo === false) {
            return false;
        }

        $name = sprintf('%s[v%s]', $locationInfo['city'] ? ($locationInfo['city'].'·'.$locationInfo['country']) : $locationInfo['country'], $locationInfo['version']);

        return [
            'name' => $name,
            'location_main' => '',
            'location_sub' => '',
            'flagpic' => '',
            'start_ip' => $ip,
            'end_ip' => $ip,
            'ip_version' => $locationInfo['version'],
            'country_en' => $locationInfo['country_en'],
            'city_en' => $locationInfo['city_en'],
            'continent_en' => $locationInfo['continent_en'],
        ];
    }

    /**
     * Resolve an IP to a two-element location label array, with an
     * in-request static cache.
     *
     * Mirrors `get_ip_location()`.
     *
     * @return array{0:string,1:string}
     */
    public static function ipLocation(string $ip, string $unknownLabel, string $userIpLabel): array
    {
        /** @var array<string, array{0: string, 1: string}> $locations */
        static $locations = [];

        if (isset($locations[$ip])) {
            return $locations[$ip];
        }

        $geoInfo = self::geoIpInfo($ip);
        /** @var string|null $geoName */
        $geoName = is_array($geoInfo) ? ($geoInfo['name'] ?? null) : null;

        return $locations[$ip] = self::ipLocationLabels($geoName, $ip, $unknownLabel, $userIpLabel);
    }

    /**
     * Locale-aware wrapper for {@see ipLocation()}, mirroring the legacy
     * `get_ip_location()` helper.
     *
     * @return array{0:string,1:string}
     */
    public static function ipLocationWithContext(string $ip): array
    {

        return self::ipLocation(
            $ip,
            (string) (__('functions.text_unknown')),
            (string) (__('functions.text_user_ip')),
        );
    }
}
