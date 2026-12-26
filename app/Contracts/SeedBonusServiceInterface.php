<?php

declare(strict_types=1);

namespace App\Contracts;

interface SeedBonusServiceInterface
{
    /**
     * @param  array<int>|null  $torrentIdArr
     * @return array<string, mixed>
     */
    public function calculateForUser(int $uid, ?array $torrentIdArr = null): array;

    public function haremAddition(int $uid): float|int|string;

    /**
     * @param  array<int|string, mixed>  $user
     * @param  array<string, mixed>  $bonusResult
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function buildBonusTableForUser(array $user, array $bonusResult = [], array $options = []): array;
}
