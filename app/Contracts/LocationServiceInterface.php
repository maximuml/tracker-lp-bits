<?php

declare(strict_types=1);

namespace App\Contracts;

use Illuminate\Support\Collection;

interface LocationServiceInterface
{
    /**
     * @param  array<string, string>  $data
     */
    public function createLocation(array $data): bool;

    /**
     * @param  array<string, string>  $data
     */
    public function updateLocation(int $id, array $data): bool;

    public function deleteLocation(int $id): void;

    public function countLocations(?int $rangeStartIp = null, ?int $rangeEndIp = null): int;

    /**
     * @return Collection<int, \stdClass>
     */
    public function listLocations(int $offset, int $limit, ?int $rangeStartIp = null, ?int $rangeEndIp = null): Collection;

    /**
     * @return array<string, mixed>|null
     */
    public function findLocation(int $id): ?array;
}
