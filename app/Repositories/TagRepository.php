<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\Permission;
use App\Contracts\Repositories\TagRepositoryInterface;
use App\Models\Tag;
use App\Models\Torrent;
use App\Models\TorrentTag;
use App\Support\Html\SafeHtml;
use App\Support\Json;
use App\Support\Logger;
use App\Support\State\TagRepositoryState;
use App\Support\TorrentTags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TagRepository extends BaseRepository implements TagRepositoryInterface
{
    public static function resetState(): void
    {
        TagRepositoryState::instance()->reset();
    }

    /**
     * @param  array<int|string, mixed>  $params
     * @return mixed
     */
    public function getList(array $params)
    {
        $query = $this->createBasicQuery();

        return $query->paginate();
    }

    /**
     * @param  array<int|string, mixed>  $params
     * @return mixed
     */
    public function store(array $params)
    {
        /** @var array<string, mixed> $params */
        $model = Tag::query()->create($params);

        return $model;
    }

    /**
     * @param  array<int|string, mixed>  $params
     * @param  mixed  $id
     * @return mixed
     */
    public function update(array $params, $id)
    {
        $model = Tag::query()->findOrFail(is_numeric($id) ? (int) $id : 0);
        /** @var array<string, mixed> $params */
        $model->update($params);

        return $model;
    }

    /**
     * @param  mixed  $id
     * @return mixed
     */
    public function getDetail($id)
    {
        $model = Tag::query()->findOrFail(is_numeric($id) ? (int) $id : 0);

        return $model;
    }

    /**
     * @param  mixed  $id
     * @return mixed
     */
    public function delete($id)
    {
        $model = Tag::query()->findOrFail(is_numeric($id) ? (int) $id : 0);
        $result = $model->delete();

        return $result;
    }

    /**
     * @return Builder<Tag>
     */
    public function createBasicQuery(): Builder
    {
        return Tag::query()->orderBy('priority', 'desc')->orderBy('id', 'desc');
    }

    /**
     * @param  array<int|string, mixed>  $checked
     * @param  mixed  $ignorePermission
     */
    public function renderCheckbox(int $searchBoxId, array $checked = [], $ignorePermission = false): View
    {
        $results = $this->listAll($searchBoxId);
        if (! $ignorePermission && ! Permission::canSetTorrentSpecialTag()) {
            $specialTags = Tag::listSpecial();
            $results = $results->filter(fn ($item) => ! in_array($item->id, $specialTags));
        }
        $tags = [];
        foreach ($results as $value) {
            $tags[] = [
                'id' => $value->id,
                'name' => (string) $value->name,
                'checked' => in_array($value->id, $checked),
            ];
        }

        return view('components.tags.checkboxes', ['searchBoxId' => $searchBoxId, 'tags' => $tags]);
    }

    /**
     * @param  array<int|string, mixed>  $renderIdArr
     * @param  mixed  $withFilterLink
     */
    public function renderSpan(int $searchBoxId, array $renderIdArr = [], $withFilterLink = false): SafeHtml
    {
        $tags = [];
        foreach ($this->listAll($searchBoxId) as $value) {
            if (in_array($value->id, $renderIdArr) || (isset($renderIdArr[0]) && $renderIdArr[0] == '*')) {
                $tags[] = [
                    'id' => $value->id,
                    'name' => (string) $value->name,
                    'description' => (string) $value->description,
                ];
            }
        }

        return SafeHtml::fromView('components.tags.spans', ['tags' => $tags, 'withLink' => (bool) $withFilterLink]);
    }

    /** @return  mixed */
    public function migrateTorrentTag()
    {
        $page = 1;
        $size = 1000;
        $baseQuery = Torrent::query()->where('tags', '>', 0);
        Logger::writeWithContext((string) ('torrent to migrate hr counts: '.(clone $baseQuery)->count()), (string) 'info', (bool) false);
        $dateTimeStringNow = date('Y-m-d H:i:s');
        $tags = [];
        $priority = count(Tag::DEFAULTS);
        foreach (Tag::DEFAULTS as $value) {
            $attributes = [
                'name' => $value['name'],
            ];
            $values = [
                'priority' => $priority,
                'color' => $value['color'],
                'created_at' => $dateTimeStringNow,
                'updated_at' => $dateTimeStringNow,
            ];
            $tags[] = Tag::query()->firstOrCreate($attributes, $values);
            $priority--;
        }
        Logger::writeWithContext((string) 'insert default tags done!', (string) 'info', (bool) false);

        $rows = [];
        while (true) {
            $logPrefix = "page: $page, size: $size";
            $results = (clone $baseQuery)->forPage($page, $size)->get();
            if ($results->isEmpty()) {
                Logger::writeWithContext((string) "{$logPrefix}, no more data...", (string) 'info', (bool) false);
                break;
            }
            foreach ($results as $torrent) {
                foreach ($tags as $key => $tag) {
                    $currentValue = pow(2, $key);
                    $torrentTagsMask = $torrent->getAttributes()['tags'] ?? 0;
                    if ($currentValue & (is_numeric($torrentTagsMask) ? (int) $torrentTagsMask : 0)) {
                        // this torrent has this tag
                        $rows[] = [
                            'torrent_id' => (int) $torrent->id,
                            'tag_id' => (int) $tag->id,
                            'created_at' => $dateTimeStringNow,
                            'updated_at' => $dateTimeStringNow,
                        ];
                    }
                }
            }
            $page++;
        }
        if (! empty($rows)) {
            DB::table('torrent_tags')->upsert($rows, ['torrent_id', 'tag_id'], ['updated_at']);
        }
        Logger::writeWithContext((string) '[MIGRATE_TORRENT_TAG] done!', (string) 'info', (bool) false);

        return count($rows);
    }

    public function getOrderByFieldIdString(): string
    {
        $state = TagRepositoryState::instance();
        $orderByFieldIdString = $state->orderByFieldIdString;
        if ($orderByFieldIdString === null) {
            $results = $this->createBasicQuery()->get(['id']);
            $orderByFieldIdString = $results->isEmpty() ? '0' : $results->implode('id', ',');
            $state->orderByFieldIdString = $orderByFieldIdString;
        }

        return $orderByFieldIdString;
    }

    /**
     * Persist tag assignments for a torrent.
     *
     * Mirrors the legacy {@see TorrentTags::insert()}.
     *
     * @param  array<int, int>  $tagIdArr
     */
    public function syncTorrentTags(int|string $torrentId, array $tagIdArr, bool $sync = false): void
    {
        $specialTags = Tag::listSpecial();
        $canSetSpecialTag = Permission::canSetTorrentSpecialTag();
        $dateTimeStringNow = date('Y-m-d H:i:s');

        if ($sync) {
            $delQuery = TorrentTag::query()->where('torrent_id', $torrentId);
            if (! $canSetSpecialTag) {
                $delQuery->whereNotIn('tag_id', $specialTags);
            }
            $delQuery->delete();
        }

        if (empty($tagIdArr)) {
            return;
        }

        $records = [];
        foreach ($tagIdArr as $tagId) {
            if (in_array($tagId, $specialTags) && ! $canSetSpecialTag) {
                Logger::writeWithContext("special tag: $tagId, and user no permission");

                continue;
            }
            if (! isset($records[$tagId])) {
                $records[$tagId] = [
                    'torrent_id' => $torrentId,
                    'tag_id' => $tagId,
                    'created_at' => $dateTimeStringNow,
                    'updated_at' => $dateTimeStringNow,
                ];
            }
        }

        if (empty($records)) {
            return;
        }

        Logger::writeWithContext("[INSERT_TAGS], torrent: $torrentId with tags: ".Json::encode($tagIdArr));
        TorrentTag::query()->insert(array_values($records));
    }

    /**
     * @return EloquentCollection<int, Tag>
     */
    public function listAll(int $searchBoxId = 0): EloquentCollection
    {
        $state = TagRepositoryState::instance();
        $allTags = $state->allTags;
        if ($allTags === null) {
            $allTags = $state->allTags = $this->createBasicQuery()->get();
        }
        if ($searchBoxId > 0) {
            return $allTags->filter(fn (Tag $d) => in_array($d->mode, [0, $searchBoxId]));
        }

        return $allTags;
    }
}
