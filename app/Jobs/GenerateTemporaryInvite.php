<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\Repositories\ToolRepositoryInterface;
use App\Repositories\InviteRepository;
use App\Support\Cache as AppCache;
use App\Support\Logger;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class GenerateTemporaryInvite implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private int $count;

    private string $idRedisKey;

    private int $days;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(string $idRedisKey, int $days, int $count)
    {
        $this->idRedisKey = $idRedisKey;
        $this->days = $days;
        $this->count = $count;
        $this->onQueue('default');
    }

    public int $tries = 1;

    public int $timeout = 1800;

    public int $backoff = 60;

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle(ToolRepositoryInterface $toolRep, InviteRepository $inviteRepository)
    {
        $beginTimestamp = microtime(true);
        $idStr = Cache::get($this->idRedisKey);
        $logPrefix = 'idRedisKey: '.$this->idRedisKey;
        if (empty($idStr)) {
            Logger::writeWithContext((string) "{$logPrefix}, no idStr...", (string) 'info', (bool) false);

            return;
        }
        /** @var string $idStr */
        $idArr = explode(',', $idStr);
        $count = count($idArr);
        $logPrefix .= ", count: $count";
        Logger::writeWithContext((string) "{$logPrefix}, going to handle...", (string) 'info', (bool) false);
        $now = Carbon::now();
        $expiredAt = Carbon::now()->addDays($this->days);
        foreach ($idArr as $uid) {
            try {
                $hashArr = $toolRep->generateUniqueInviteHash([], $this->count, $this->count);
                $data = [];
                foreach ($hashArr as $hash) {
                    $data[] = [
                        'inviter' => $uid,
                        'invitee' => '',
                        'hash' => $hash,
                        'valid' => 0,
                        'expired_at' => $expiredAt,
                        'created_at' => $now,
                    ];
                }
                if (! empty($data)) {
                    $inviteRepository->insertInvites($data);
                }
                Logger::writeWithContext((string) "{$logPrefix}, success add {$this->count} temporary invite ({$this->days} days) to {$uid}", (string) 'info', (bool) false);
            } catch (\Exception $exception) {
                Logger::writeWithContext((string) ("{$logPrefix}, fail add {$this->count} temporary invite ({$this->days} days) to {$uid}: ".$exception->getMessage()), (string) 'error', (bool) false);
            }
        }
        AppCache::forgetWithLocales($this->idRedisKey);
        Logger::writeWithContext((string) ("{$logPrefix}, handle done, cost time: ".(microtime(true) - $beginTimestamp).' seconds.'), (string) 'info', (bool) false);
    }

    /**
     * Handle a job failure.
     *
     * @return void
     */
    public function failed(\Throwable $exception)
    {
        Logger::writeWithContext((string) ('failed: '.$exception->getMessage().$exception->getTraceAsString()), (string) 'error', (bool) false);
    }
}
