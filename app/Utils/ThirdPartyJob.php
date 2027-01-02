<?php

declare(strict_types=1);

namespace App\Utils;

use App\Jobs\BuyTorrent;
use App\Support\Cast;
use App\Support\Lock;
use App\Support\Logger;
use App\Support\Strings;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

final class ThirdPartyJob
{
    private static string $queueKey = 'nexus_third_party_job';

    private static int $size = 20;

    const JOB_BUY_TORRENT = 'buyTorrent';

    public function __invoke(): void
    {
        $lockName = Strings::namespaceToSnake(__METHOD__);
        $lock = new Lock($lockName, 600);
        if (! $lock->get()) {
            Logger::writeWithContext((string) "can not get lock: {$lockName}, return ...", (string) 'info', (bool) false);

            return;
        }
        /** @var \Redis $client */
        $client = Redis::connection()->client();
        /** @var list<string> $list */
        $list = $client->lRange(self::$queueKey, 0, self::$size);
        $successCount = 0;
        foreach ($list as $item) {
            $data = json_decode($item, true);
            /** @var array{name: string, ...}|null $data */
            if (is_array($data) && ! empty($data['name'])) {
                $successCount++;
                match ($data['name']) {
                    self::JOB_BUY_TORRENT => self::enqueueJobBuyTorrent($data),
                    default => throw new \InvalidArgumentException("invalid name: {$data['name']}")
                };
            } else {
                Logger::writeWithContext((string) sprintf('%s no name, skip', $item), (string) 'error', (bool) false);
            }
            $client->lRem(self::$queueKey, $item);
        }
        Logger::writeWithContext((string) sprintf('success dispatch %s jobs', $successCount), (string) 'info', (bool) false);
        $lock->release();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private static function enqueueJobBuyTorrent(array $params): void
    {
        if (! empty($params['user_id']) && ! empty($params['torrent_id'])) {
            $job = new BuyTorrent(Cast::toInt($params['user_id']), Cast::toInt($params['torrent_id']));
            Queue::push($job);
        } else {
            Logger::writeWithContext((string) ('no user_id or torrent_id: '.json_encode($params)), (string) 'error', (bool) false);
        }
    }
}
