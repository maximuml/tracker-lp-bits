<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\SeedBonusServiceInterface;
use App\Support\Html\SafeHtml;

/**
 * Deterministic seed-bonus double for page-level integration tests.
 *
 * Bonus math and table assembly stay covered by SeedBonusServiceTest and
 * BonusCalculatorTest; consumers only need a stable result shape.
 */
final class FakeSeedBonusService implements SeedBonusServiceInterface
{
    /** @var list<array{method: string, uid: int}> */
    private array $calls = [];

    public function calculateForUser(int $uid, ?array $torrentIdArr = null): array
    {
        $this->record('calculateForUser', $uid);

        return [
            'seed_points' => 1.5,
            'seed_bonus' => 1.5,
            'A' => 2.0,
            'count' => 1,
            'torrent_peer_count' => 1,
            'size' => '2147483648',
            'last_action' => '2026-01-01 00:00:00',
            'official_bonus' => 0.5,
            'official_a' => 1.0,
            'official_torrent_peer_count' => 1,
            'official_size' => '1073741824',
            'donor_times' => 1.0,
            'official_additional_factor' => 0.0,
            'ip_arr' => ['127.0.0.1'],
        ];
    }

    public function haremAddition(int $uid): int
    {
        $this->record('haremAddition', $uid);

        return 0;
    }

    public function buildBonusTableForUser(array $user, array $bonusResult = [], array $options = []): array
    {
        $this->record('buildBonusTableForUser', (int) ($user['id'] ?? 0));

        return [
            'table' => SafeHtml::fromTrustedHtml('<table class="fake-seed-bonus"><tr><td>fake</td></tr></table>'),
            'has_official_addition' => true,
            'official_addition_factor' => 0.0,
            'has_harem_addition' => false,
            'harem_addition_factor' => null,
        ];
    }

    /** @return list<array{method: string, uid: int}> */
    public function calls(): array
    {
        return $this->calls;
    }

    private function record(string $method, int $uid): void
    {
        $this->calls[] = ['method' => $method, 'uid' => $uid];
    }
}
