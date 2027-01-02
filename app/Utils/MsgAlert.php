<?php

declare(strict_types=1);

namespace App\Utils;

use App\Support\Cast;
use App\Support\RedisGuard;
use App\Support\UserDisplay;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Redis;

#[Scoped]
final class MsgAlert
{
    /** @var array<string, array<string, mixed>> */
    private array $alerts = [];

    private string $redisKeyPrefix = 'nexus_alerts';

    public function __construct()
    {
        /** @var list<string> $result */
        $result = RedisGuard::attempt(
            function () {
                /** @var \Redis $client */
                $client = Redis::connection()->client();

                return $client->lRange($this->getListKey(), 0, 10);
            },
            []
        );
        if (! empty($result)) {
            $nowTimestamp = time();
            $valid = [];
            foreach ($result as $item) {
                $arr = json_decode($item, true);
                if (is_array($arr) && ($arr['deadline'] ?? 0) > $nowTimestamp) {
                    /** @var array<string, mixed> $arr */
                    $valid[Cast::toStr($arr['name'] ?? '')] = $arr;
                } else {
                    RedisGuard::attempt(function () use ($item) {
                        /** @var \Redis $client */
                        $client = Redis::connection()->client();

                        return $client->lRem($this->getListKey(), $item, 0);
                    });
                }
            }
            $this->alerts = $valid;
        }
    }

    private function __clone() {}

    public static function resetState(): void
    {
        app()->forgetInstance(self::class);
    }

    public static function getInstance(): MsgAlert
    {
        return app(self::class);
    }

    public function add(string $name, int $deadline, string $text, string $url = '', string $color = 'red'): void
    {
        if (! isset($this->alerts[$name])) {
            $params = compact('name', 'deadline', 'text', 'url', 'color');
            $this->alerts[$name] = $params;
            RedisGuard::attempt(function () use ($params) {
                /** @var \Redis $client */
                $client = Redis::connection()->client();

                return $client->rPush($this->getListKey(), json_encode($params));
            });
        }
    }

    private function getListKey(): string
    {
        return sprintf('%s:%s', $this->redisKeyPrefix, UserDisplay::currentId());
    }

    /**
     * Queued alerts still inside their deadline, as plain data so callers
     * can render them through the shared chrome view model.
     *
     * @return list<array{url: string, text: string, color: string}>
     */
    public static function pendingAlerts(): array
    {
        $nowTimestamp = time();
        $alerts = [];
        foreach (self::getInstance()->alerts as $item) {
            /** @var array{url: string, text: string, color: string, deadline: int|float} $item */
            if ($item['deadline'] > $nowTimestamp) {
                $alerts[] = [
                    'url' => $item['url'] ?: '',
                    'text' => $item['text'],
                    'color' => $item['color'] ?: 'red',
                ];
            }
        }

        return $alerts;
    }
}
