<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\LocationServiceInterface;
use Illuminate\Support\Collection;

/**
 * Recording location-service double for controller boundary tests.
 * Validation and persistence stay covered by LocationServiceTest.
 */
final class FakeLocationService implements LocationServiceInterface
{
    /** @var list<array{method: string, id?: int, data?: array<string, string>}> */
    private array $calls = [];

    public function createLocation(array $data): bool
    {
        $this->calls[] = ['method' => 'createLocation', 'data' => $data];

        return true;
    }

    public function updateLocation(int $id, array $data): bool
    {
        $this->calls[] = ['method' => 'updateLocation', 'id' => $id, 'data' => $data];

        return true;
    }

    public function deleteLocation(int $id): void
    {
        $this->calls[] = ['method' => 'deleteLocation', 'id' => $id];
    }

    public function countLocations(?int $rangeStartIp = null, ?int $rangeEndIp = null): int
    {
        return 0;
    }

    public function listLocations(int $offset, int $limit, ?int $rangeStartIp = null, ?int $rangeEndIp = null): Collection
    {
        return new Collection;
    }

    public function findLocation(int $id): ?array
    {
        return null;
    }

    /** @return list<array{method: string, id?: int, data?: array<string, string>}> */
    public function calls(): array
    {
        return $this->calls;
    }
}
