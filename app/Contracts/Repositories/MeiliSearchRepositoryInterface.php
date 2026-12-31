<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\Torrent;
use App\Models\User;
use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;

interface MeiliSearchRepositoryInterface
{
    public function getClient(): Client;

    public function isEnabled(): bool;

    public function import(): int|false;

    /**
     * @return list<string>
     */
    public function getRequiredFields(): array;

    /**
     * @param  int|list<int>|null  $id
     */
    public function doImportFromDatabase(int|array|null $id = null, ?Indexes $index = null): int|false;

    /**
     * @param  array<int|string, mixed>  $params
     * @param  mixed  $user
     * @return array{total: int, list: list<array<string, mixed>>}
     */
    public function search(array $params, $user);

    /**
     * @return array<int, array<string, mixed>>
     */
    public function autocomplete(string $query, int $limit, User $user): array;

    public function getIndex(): Indexes;

    public function formatValueForMeili(string $field, mixed $value): int|string|false;

    /**
     * @param  int|list<int>  $id
     * @return mixed
     */
    public function deleteDocuments(int|array $id);

    /**
     * Name of the temp index currently being rebuilt, or null outside
     * a rebuild window. While set, live writes must be mirrored to it.
     */
    public function rebuildIndexName(): ?string;

    /**
     * Mirror one torrent document into the index currently being rebuilt.
     */
    public function mirrorToRebuildIndex(Torrent $torrent): void;

    /**
     * Mirror a delete into the index currently being rebuilt.
     *
     * @param  array<int|string, mixed>  $ids
     */
    public function mirrorDeleteToRebuildIndex(array $ids): void;
}
