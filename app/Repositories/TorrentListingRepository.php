<?php

declare(strict_types=1);

namespace App\Repositories;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TorrentListingRepository
{
    private static function intVal(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** @param  array<int|string, mixed>  $options */
    public function getCount(array $options): int
    {
        $query = $this->buildBaseQuery($options);

        return $query->count();
    }

    /**
     * @param  array<int|string, mixed>  $options
     * @return array<int|string, mixed>
     */
    public function getList(array $options): array
    {
        $query = $this->buildBaseQuery($options)
            ->select($options['fields'])
            ->selectRaw('? as search_box_id', [$options['search_box_id']])
            ->offset(self::intVal($options['offset'] ?? 0))
            ->limit(self::intVal($options['limit'] ?? 0));

        $orderBy = $options['order_by'] ?? [];
        foreach (is_iterable($orderBy) ? $orderBy : [] as $order) {
            [$column, $direction] = is_array($order) ? array_pad($order, 2, 'asc') : [$order, 'asc'];
            $direction = match (is_string($direction) ? strtolower($direction) : '') {
                'desc' => 'desc',
                default => 'asc',
            };
            $query->orderBy(is_scalar($column) ? (string) $column : '', $direction);
        }

        return $query->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * @param  array<int|string, mixed>  $options
     */
    private function buildBaseQuery(array $options): Builder
    {
        $query = DB::table('torrents');

        if (! empty($options['join_users'])) {
            $query = $query->leftJoin('users', 'torrents.owner', '=', 'users.id');
        }

        if (! empty($options['join_torrent_tags']) && ! empty($options['tag_id'])) {
            $query = $query->join('torrent_tags', function (JoinClause $join) use ($options) {
                $join->on('torrents.id', '=', 'torrent_tags.torrent_id')
                    ->where('torrent_tags.tag_id', $options['tag_id']);
            });
        }

        if (! empty($options['join_torrent_extras'])) {
            $query = $query->join('torrent_extras', 'torrents.id', '=', 'torrent_extras.torrent_id');
        }

        $whereRaw = $options['where'] ?? '';
        $where = preg_replace('/^WHERE\s+/i', '', is_scalar($whereRaw) ? (string) $whereRaw : '');
        if ($where !== null && $where !== '') {
            $whereBindings = $options['where_bindings'] ?? [];
            $query = $query->whereRaw($where, $whereBindings); // @phpstan-ignore argument.type
        }

        return $query;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getHotSearch(int $secondsBack = 259200): array
    {
        return DB::table('suggest')
            ->select('keywords')
            ->selectRaw('COUNT(DISTINCT userid) as count')
            ->where('adddate', '>', Carbon::createFromTimestamp(TIMENOW - $secondsBack)->format('Y-m-d H:i:s'))
            ->groupBy('keywords')
            ->orderByDesc('count')
            ->limit(15)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * Keyword suggestions matching a prefix, most frequent first.
     *
     * @return Collection<int, \stdClass>
     */
    public function suggestKeywords(string $prefix, int $limit = 10): Collection
    {
        return DB::table('suggest')
            ->selectRaw('keywords AS suggest, COUNT(*) AS count')
            ->where('keywords', 'like', addcslashes($prefix, '%_\\').'%')
            ->groupBy('keywords')
            ->orderByDesc('count')
            ->orderByDesc('keywords')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordSuggestKeyword(array $data): void
    {
        DB::table('suggest')->insert($data);
    }

    public function cleanupSuggest(int $secondsBack = 518400): void
    {
        DB::table('suggest')
            ->where('adddate', '<', Carbon::createFromTimestamp(TIMENOW - $secondsBack)->format('Y-m-d H:i:s'))
            ->delete();
    }
}
