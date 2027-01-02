<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class UserListingRepository
{
    /** @return  list<array{id: int|string, name: string}> */
    public function getCountries(): array
    {
        /** @var list<array{id: int|string, name: string}> $rows */
        $rows = DB::table('countries')
            ->select('id', 'name')
            ->orderBy('name')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        return $rows;
    }

    /** @param  array<int|string, mixed>  $filters */
    public function countUsers(array $filters): int
    {
        return $this->buildUserQuery($filters)->count();
    }

    /**
     * @param  array<int|string, mixed>  $filters
     * @return list<array{id: int|string, class: int|string, added: string, last_access: string, country: int|string, country_flagpic: string|null, country_name: string|null}>
     */
    public function listUsers(array $filters, int $offset, int $perPage): array
    {
        $query = $this->buildUserQuery($filters)
            ->leftJoin('countries as c', 'u.country', '=', 'c.id')
            ->select('u.id', 'u.class', 'u.added', 'u.last_access', 'u.country')
            ->addSelect(['c.flagpic as country_flagpic', 'c.name as country_name'])
            ->orderBy('u.username')
            ->offset($offset)
            ->limit($perPage);

        /** @var list<array{id: int|string, class: int|string, added: string, last_access: string, country: int|string, country_flagpic: string|null, country_name: string|null}> $rows */
        $rows = $query->get()->map(fn ($row) => (array) $row)->all();

        return $rows;
    }

    /**
     * @param  array<int|string, mixed>  $filters
     */
    private function buildUserQuery(array $filters): Builder
    {
        $search = is_scalar($filters['search'] ?? null) ? trim((string) $filters['search']) : '';
        $class = $filters['class'] ?? '-';
        $country = is_numeric($filters['country'] ?? null) ? (int) $filters['country'] : 0;
        $letter = is_scalar($filters['letter'] ?? null) ? trim((string) $filters['letter']) : '';

        $query = DB::table('users as u')->where('u.status', UserStatus::CONFIRMED->value);

        if ($search !== '') {
            $query->where('u.username', 'like', '%'.addcslashes($search, '%_\\').'%');
        } elseif ($letter !== '') {
            $query->where('u.username', 'like', addcslashes($letter, '%_\\').'%');
        }

        if ($class !== '-') {
            $query->where('u.class', $class);
        }

        if ($country > 0) {
            $query->where('u.country', $country);
        }

        return $query;
    }

    /**
     * @param  array<int>  $userIds
     * @param  array<int|string, string>  $ips
     * @return array<string, mixed>
     */
    public function getSearchExtraStats(array $userIds, array $ips, int $minClassRead): array
    {
        $userIds = array_values(array_filter(array_map('intval', $userIds)));

        if ($userIds === []) {
            return ['peers' => [], 'posts' => [], 'comments' => [], 'bannedIps' => []];
        }

        $peers = DB::table('peers')
            ->whereIn('userid', $userIds)
            ->selectRaw('userid, SUM(uploaded) AS pul, SUM(downloaded) AS pdl')
            ->groupBy('userid')
            ->get()
            ->mapWithKeys(fn ($row) => [is_numeric($row->userid ?? null) ? (int) $row->userid : 0 => ['pul' => is_numeric($row->pul ?? null) ? (float) $row->pul : 0.0, 'pdl' => is_numeric($row->pdl ?? null) ? (float) $row->pdl : 0.0]])
            ->all();

        $posts = DB::table('posts as p')
            ->leftJoin('topics as t', 'p.topicid', '=', 't.id')
            ->leftJoin('forums as f', 't.forumid', '=', 'f.id')
            ->whereIn('p.userid', $userIds)
            ->where('f.minclassread', '<=', $minClassRead)
            ->selectRaw('p.userid, COUNT(DISTINCT p.id) AS count')
            ->groupBy('p.userid')
            ->get()
            ->mapWithKeys(fn ($row) => [is_numeric($row->userid ?? null) ? (int) $row->userid : 0 => is_numeric($row->count ?? null) ? (int) $row->count : 0])
            ->all();

        $comments = DB::table('comments')
            ->whereIn('user', $userIds)
            ->selectRaw('user, COUNT(id) AS count')
            ->groupBy('user')
            ->get()
            ->mapWithKeys(fn ($row) => [is_numeric($row->user ?? null) ? (int) $row->user : 0 => is_numeric($row->count ?? null) ? (int) $row->count : 0])
            ->all();

        $bannedIps = [];
        $ipLongs = [];
        foreach ($ips as $ip) {
            $ip = (string) $ip;
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $ipLongs[$ip] = (int) ip2long($ip);
            }
        }

        if ($ipLongs !== []) {
            $bans = DB::table('bans')->get(['first', 'last'])->all();
            foreach ($ipLongs as $ip => $nip) {
                foreach ($bans as $ban) {
                    $first = is_numeric($ban->first ?? null) ? (int) $ban->first : 0;
                    $last = is_numeric($ban->last ?? null) ? (int) $ban->last : 0;
                    if ($nip >= $first && $nip <= $last) {
                        $bannedIps[$ip] = true;
                        break;
                    }
                }
            }
        }

        return compact('peers', 'posts', 'comments', 'bannedIps');
    }

    /**
     * Confirmed+enabled user ids in the given classes (bulk-message target list).
     *
     * @param  array<int>  $classIds
     * @return array<int>
     */
    public function listConfirmedEnabledIdsByClasses(array $classIds): array
    {
        return DB::table('users')
            ->whereIn('class', $classIds)
            ->where('enabled', true)
            ->where('status', UserStatus::CONFIRMED->value)
            ->pluck('id')
            ->map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all();
    }

    /**
     * @param  list<int>  $excludeIds
     * @return Collection<int, User>
     */
    public function listAboveClassExcluding(int $class, array $excludeIds): Collection
    {
        return User::query()
            ->where('class', '>=', $class)
            ->when(! empty($excludeIds), function ($q) use ($excludeIds) {
                $q->whereNotIn('id', $excludeIds);
            })
            ->orderBy('username')
            ->get(['id AS userid', 'username']);
    }
}
