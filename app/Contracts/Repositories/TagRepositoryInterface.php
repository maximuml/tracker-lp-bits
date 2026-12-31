<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\Tag;
use App\Support\Html\SafeHtml;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\View\View;

interface TagRepositoryInterface
{
    /**
     * @param  array<int|string, mixed>  $params
     * @return mixed
     */
    public function getList(array $params);

    /**
     * @param  array<int|string, mixed>  $params
     * @return mixed
     */
    public function store(array $params);

    /**
     * @param  array<int|string, mixed>  $params
     * @param  mixed  $id
     * @return mixed
     */
    public function update(array $params, $id);

    /**
     * @param  mixed  $id
     * @return mixed
     */
    public function getDetail($id);

    /**
     * @param  mixed  $id
     * @return mixed
     */
    public function delete($id);

    /**
     * @return Builder<Tag>
     */
    public function createBasicQuery(): Builder;

    /**
     * @param  array<int|string, mixed>  $checked
     * @param  mixed  $ignorePermission
     */
    public function renderCheckbox(int $searchBoxId, array $checked = [], $ignorePermission = false): View;

    /**
     * @param  array<int|string, mixed>  $renderIdArr
     * @param  mixed  $withFilterLink
     */
    public function renderSpan(int $searchBoxId, array $renderIdArr = [], $withFilterLink = false): SafeHtml;

    /**
     * @return mixed
     */
    public function migrateTorrentTag();

    public function getOrderByFieldIdString(): string;

    /**
     * @param  array<int, int>  $tagIdArr
     */
    public function syncTorrentTags(string|int $torrentId, array $tagIdArr, bool $sync = false): void;

    /** @return Collection<int, Tag> */
    public function listAll(int $searchBoxId = 0): Collection;
}
