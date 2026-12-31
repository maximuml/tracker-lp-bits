<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\StyleRepositoryInterface;
use App\Support\State\StyleRepositoryState;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class StyleRepository implements StyleRepositoryInterface
{
    public static function resetState(): void
    {
        StyleRepositoryState::instance()->reset();
    }

    /**
     * @return Collection<int, \stdClass>
     */
    public function listOrderedByName(): Collection
    {
        return DB::table('stylesheets')->orderBy('name')->get();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        return StyleRepositoryState::instance()->rows ??= self::queryAll();
    }

    /**
     * Fresh read bypassing the per-process memo (and updating it), for
     * callers revalidating a stale cache.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchAll(): array
    {
        return StyleRepositoryState::instance()->rows = self::queryAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function queryAll(): array
    {
        $rows = [];
        foreach (DB::table('stylesheets')->orderBy('id')->get() as $rawRow) {
            /** @var array<string, mixed> $row */
            $row = (array) $rawRow;
            $rows[is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0] = $row;
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function row(int|string $id): ?array
    {
        return $this->all()[(int) $id] ?? null;
    }

    public function uri(int|string $id): ?string
    {
        $row = $this->row($id);

        return $row !== null ? (is_scalar($row['uri'] ?? null) ? (string) $row['uri'] : '') : null;
    }

    public function highlightColor(int|string $id): ?string
    {
        $row = $this->row($id);

        return $row !== null && is_scalar($row['hltr'] ?? null) ? (string) $row['hltr'] : null;
    }

    public function firstId(): ?int
    {
        $rows = $this->all();

        return $rows === [] ? null : (int) array_key_first($rows);
    }
}
