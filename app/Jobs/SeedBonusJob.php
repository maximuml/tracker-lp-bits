<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Repositories\UserStatRepository;
use App\Services\SeedBonusService;
use App\Support\Cache as AppCache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Json;
use App\Support\Logger;
use App\Support\UserDisplay;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class SeedBonusJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private int $beginUid;

    private int $endUid;

    private string $idStr;

    private string $requestId;

    private string $idRedisKey;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(int $beginUid, int $endUid, string $idStr, string $idRedisKey, string $requestId = '')
    {
        $this->beginUid = $beginUid;
        $this->endUid = $endUid;
        $this->idStr = $idStr;
        $this->idRedisKey = $idRedisKey;
        $this->requestId = $requestId;
        $this->onQueue('default');
    }

    /** @var int */
    public $tries = 1;

    /** @var int */
    public $timeout = 120;

    public int $backoff = 60;

    /**
     * 获取任务时，应该通过的中间件。
     *
     * @return array<int, WithoutOverlapping>
     */
    public function middleware(): array
    {
        if ($this->idRedisKey === '') {
            return [];
        }

        return [new WithoutOverlapping($this->idRedisKey)];
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle(UserStatRepository $userStatRepository, SeedBonusService $seedBonus)
    {
        $beginTimestamp = time();
        $logPrefix = sprintf(
            '[CLEANUP_CLI_CALCULATE_SEED_BONUS_HANDLE_JOB], commonRequestId: %s, beginUid: %s, endUid: %s, idStr: %s, idRedisKey: %s',
            $this->requestId, $this->beginUid, $this->endUid, $this->idStr, $this->idRedisKey
        );
        Logger::writeWithContext("$logPrefix, job start ...");

        $haremAdditionFactor = SiteConfig::current()->bonus->haremAddition();
        $officialAdditionFactor = SiteConfig::current()->bonus->officialAddition();
        $donortimes_bonus = SiteConfig::current()->bonus->donorTimes();
        $autoclean_interval_one = SiteConfig::current()->main->autocleanIntervalOne();

        $idStr = $this->idStr;
        $delIdRedisKey = false;
        if (empty($idStr) && ! empty($this->idRedisKey)) {
            $delIdRedisKey = true;
            $idStr = Cache::get($this->idRedisKey);
        }
        if (empty($idStr)) {
            Logger::writeWithContext("$logPrefix, no idStr or idRedisKey", 'error');

            return;
        }
        /** @var string $idStr */
        $idArr = array_filter(array_map('intval', explode(',', $idStr)), static fn (int $id) => $id > 0);
        $results = $userStatRepository->listStatRowsByIds($idArr, User::$commonFields)->all();
        if (empty($results)) {
            Logger::writeWithContext("$logPrefix, no data from idStr: $idStr", 'error');

            return;
        }
        if ($autoclean_interval_one <= 0) {
            // A zero interval makes the per-hour scaling below a division
            // by zero; the setting is operator input, so fail loudly.
            Logger::writeWithContext("$logPrefix, autoclean_interval_one: $autoclean_interval_one <= 0, invalid, abort", 'error');

            return;
        }
        $logFile = Logger::filePath('seed-bonus-points');
        Logger::writeWithContext("$logPrefix, [GET_UID_REAL], count: ".count($results).", logFile: $logFile");
        $logFileWriteable = is_writable(dirname($logFile)) || is_writable($logFile);
        if (! $logFileWriteable) {
            Logger::writeWithContext((string) "logFile: {$logFile} is not writeable!", (string) 'error', (bool) false);
        }
        $rows = [];
        $nowStr = now()->toDateTimeString();
        $logStr = '';
        foreach ($results as $userInfo) {
            $uid = Cast::toInt($userInfo['id'] ?? 0);
            $seedbonusValue = Cast::toFloat($userInfo['seedbonus'] ?? 0);
            $seedPointsValue = Cast::toFloat($userInfo['seed_points'] ?? 0);
            $isDonor = UserDisplay::isDonor($userInfo);
            $seedBonusResult = $seedBonus->calculateForUser($uid);
            /** @var array{seed_bonus: float|int, official_bonus: float|int, seed_points: float|int, torrent_peer_count: int, size: float|int} $seedBonusResult */
            $bonusLog = "[CLEANUP_CLI_CALCULATE_SEED_BONUS_HANDLE_USER], user: $uid, seedBonusResult: ".Json::encode($seedBonusResult);
            $all_bonus = $basicBonus = $seedBonusResult['seed_bonus'];
            $oldValue = $seedbonusValue;
            $bonusLog .= ", all_bonus: $all_bonus";
            $oldValue += $basicBonus;
            if ($isDonor && $donortimes_bonus != 0) {
                $donorAddition = $basicBonus * $donortimes_bonus;
                $all_bonus += $donorAddition;
                $bonusLog .= ", isDonor, donortimes_bonus: $donortimes_bonus, all_bonus: $all_bonus";
                $oldValue += $donorAddition;
            }
            if ($officialAdditionFactor > 0) {
                $officialAddition = $seedBonusResult['official_bonus'] * $officialAdditionFactor;
                $all_bonus += $officialAddition;
                $bonusLog .= ", officialAdditionFactor: $officialAdditionFactor, official_bonus: {$seedBonusResult['official_bonus']}, officialAddition: $officialAddition, all_bonus: $all_bonus";
                $oldValue += $officialAddition;
            }
            if ($haremAdditionFactor > 0) {
                $haremBonus = $seedBonus->haremAddition($uid);
                $haremAddition = (float) $haremBonus * (float) $haremAdditionFactor;
                $all_bonus += $haremAddition;
                $bonusLog .= ", haremAdditionFactor: $haremAdditionFactor, haremBonus: $haremBonus, haremAddition: $haremAddition, all_bonus: $all_bonus";
                $oldValue += $haremAddition;
            }
            Logger::writeWithContext((string) $bonusLog, (string) 'info', (bool) false);
            $dividend = 3600 / $autoclean_interval_one;
            $all_bonus = $all_bonus / $dividend;
            $seed_points = $seedBonusResult['seed_points'] / $dividend;
            $rows[] = [
                'id' => $uid,
                'seed_points_per_hour' => (float) $seedBonusResult['seed_points'],
                'seed_bonus_per_hour' => (float) $seedBonusResult['seed_bonus'],
                'seeding_torrent_count' => (int) $seedBonusResult['torrent_peer_count'],
                'seeding_torrent_size' => (float) $seedBonusResult['size'],
                'seed_points_updated_at' => $nowStr,
            ];
            // The accumulating columns go in atomically here rather than
            // through the upsert's absolute values: an updatePoints/credit
            // landing after listStatRowsByIds read them must not be lost.
            $userStatRepository->addSeedAccumulators($uid, (float) $seed_points, (float) $all_bonus);
            if ($logFileWriteable) {
                $logStr .= sprintf(
                    '%s|%s|%s|%s|%s|%s|%s|%s',
                    date('Y-m-d H:i:s'), $uid,
                    $seedPointsValue, number_format($seed_points, 1, '.', ''), number_format($seedPointsValue + $seed_points, 1, '.', ''),
                    $seedbonusValue, number_format($all_bonus, 1, '.', ''), number_format($seedbonusValue + $all_bonus, 1, '.', '')
                ).PHP_EOL;
            }
        }
        $result = $userStatRepository->upsertSeedBonus($rows);
        if ($delIdRedisKey) {
            AppCache::forgetWithLocales($this->idRedisKey);
        }
        // addSeedAccumulators credits users.seedbonus directly, bypassing
        // the ledger — deliberately: a bonus_logs row per seeding user per
        // interval would dwarf every other journal entry combined. The
        // user content cache still has to go, or the displayed balance
        // lags the accrual by the cache TTL.
        foreach ($rows as $row) {
            AppCache::clearUser((int) $row['id']);
        }
        // One append instead of a long-held descriptor: the job scans
        // thousands of users and a leaked fd per run exhausted long-lived
        // workers.
        if ($logFileWriteable && $logStr !== '') {
            file_put_contents($logFile, $logStr, FILE_APPEND | LOCK_EX);
        }
        $costTime = time() - $beginTimestamp;
        Logger::writeWithContext((string) sprintf("{$logPrefix}, [DONE], update user count: %s, result: %s, cost time: %s seconds", count($rows), var_export($result, true), $costTime), (string) 'info', (bool) false);
        Logger::writeWithContext((string) "{$logPrefix}, upsert users seed bonus done", (string) 'debug', (bool) false);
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
