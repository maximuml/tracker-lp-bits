<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\Permission;
use App\Enums\SitelogSecurityLevel;
use App\Models\Cheater;
use App\Models\News;
use App\Models\Poll;
use App\Models\PollAnswer;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class LogRepository
{
    private static function strVal(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @param  array<int|string, mixed>  $filters */
    public function countSiteLog(array $filters): int
    {
        $query = $this->buildSiteLogQuery($filters);

        return (int) $query->count();
    }

    /**
     * @param  array<int|string, mixed>  $filters
     * @return list<array{id: int|string, added: string, txt: string, uid: int|string, security_level: int|string}>
     */
    public function getSiteLog(array $filters, int $offset, int $perPage): array
    {
        /** @var list<array{id: int|string, added: string, txt: string, uid: int|string, security_level: int|string}> $rows */
        $rows = $this->buildSiteLogQuery($filters)
            ->orderBy('added', 'desc')
            ->offset($offset)
            ->limit($perPage)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        return $rows;
    }

    /**
     * @param  array<int|string, mixed>  $filters
     */
    private function buildSiteLogQuery(array $filters): Builder
    {
        $query = DB::table('sitelog');

        if (Permission::canViewConfidentialLog()) {
            if (in_array($filters['search'] ?? '', ['mod', 'normal'], true)) {
                $query->where('security_level', SitelogSecurityLevel::fromStringSafe($filters['search'])->value);
            }
        } else {
            $query->where('security_level', SitelogSecurityLevel::NORMAL->value);
        }

        if (! empty($filters['query'])) {
            $query->where('txt', 'like', '%'.self::strVal($filters['query']).'%');
        }

        return $query;
    }

    public function countChronicle(string $queryString): int
    {
        $query = DB::table('chronicle');
        if ($queryString !== '') {
            $query->where('txt', 'like', "%{$queryString}%");
        }

        return (int) $query->count();
    }

    /**
     * @return list<array{id: int|string, added: string, txt: string}>
     */
    public function getChronicle(string $queryString, int $offset, int $perPage): array
    {
        $query = DB::table('chronicle');
        if ($queryString !== '') {
            $query->where('txt', 'like', "%{$queryString}%");
        }

        /** @var list<array{id: int|string, added: string, txt: string}> $rows */
        $rows = $query
            ->select('id', 'added', 'txt')
            ->orderBy('added', 'desc')
            ->offset($offset)
            ->limit($perPage)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        return $rows;
    }

    /**
     * @return array{id: int|string, added: string, txt: string}|null
     */
    public function getChronicleById(int $id): ?array
    {
        $row = DB::table('chronicle')->where('id', $id)->first();

        if ($row === null) {
            return null;
        }

        /** @var array{id: int|string, added: string, txt: string} */
        return (array) $row;
    }

    public function addChronicle(int $userId, string $txt): void
    {
        DB::table('chronicle')->insert([
            'userid' => $userId,
            'added' => Carbon::now()->toDateTimeString(),
            'txt' => $txt,
        ]);
    }

    public function updateChronicle(int $id, string $txt): int
    {
        return DB::table('chronicle')->where('id', $id)->update(['txt' => $txt]);
    }

    public function deleteChronicle(int $id): int
    {
        return DB::table('chronicle')->where('id', $id)->delete();
    }

    /** @param  array<int|string, mixed>  $filters */
    public function countNews(array $filters): int
    {
        $query = News::query();

        if (! empty($filters['query'])) {
            switch ($filters['search'] ?? '') {
                case 'title':
                    $query->where('title', 'like', '%'.self::strVal($filters['query']).'%');
                    break;
                case 'body':
                    $query->where('body', 'like', '%'.self::strVal($filters['query']).'%');
                    break;
                case 'both':
                    $query->where(function ($q) use ($filters) {
                        $q->where('body', 'like', '%'.self::strVal($filters['query']).'%')
                            ->orWhere('title', 'like', '%'.self::strVal($filters['query']).'%');
                    });
                    break;
            }
        }

        return (int) $query->count();
    }

    /**
     * @param  array<int|string, mixed>  $filters
     * @return list<array{id: int|string, added: string, body: string, title: string}>
     */
    public function getNews(array $filters, int $offset, int $perPage): array
    {
        $query = News::query();

        if (! empty($filters['query'])) {
            switch ($filters['search'] ?? '') {
                case 'title':
                    $query->where('title', 'like', '%'.self::strVal($filters['query']).'%');
                    break;
                case 'body':
                    $query->where('body', 'like', '%'.self::strVal($filters['query']).'%');
                    break;
                case 'both':
                    $query->where(function ($q) use ($filters) {
                        $q->where('body', 'like', '%'.self::strVal($filters['query']).'%')
                            ->orWhere('title', 'like', '%'.self::strVal($filters['query']).'%');
                    });
                    break;
            }
        }

        /** @var list<array{id: int|string, added: string, body: string, title: string}> $rows */
        $rows = $query
            ->select('id', 'added', 'body', 'title')
            ->orderBy('added', 'desc')
            ->offset($offset)
            ->limit($perPage)
            ->get()
            ->map(fn ($news) => $news->toArray())
            ->all();

        return $rows;
    }

    public function getPollCount(): int
    {
        return (int) Poll::query()->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getPollsExceptFirst(): array
    {
        $count = $this->getPollCount();
        if ($count <= 1) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = Poll::query()
            ->orderBy('id', 'desc')
            ->offset(1)
            ->limit($count - 1)
            ->get()
            ->map(fn ($poll) => $poll->toArray())
            ->all();

        return $rows;
    }

    public function deletePoll(int $pollId): void
    {
        PollAnswer::query()->where('pollid', $pollId)->delete();
        Poll::query()->where('id', $pollId)->delete();
    }

    /**
     * @return array<int, int>
     */
    public function getPollVoteCounts(int $pollId): array
    {
        $selections = PollAnswer::query()
            ->where('pollid', $pollId)
            ->where('selection', '<', 20)
            ->pluck('selection')
            ->map(fn (mixed $s): int => is_numeric($s) ? (int) $s : 0);

        $counts = [];
        foreach ($selections as $selection) {
            $counts[$selection] = ($counts[$selection] ?? 0) + 1;
        }

        return $counts;
    }

    public function deleteOldCheaters(string $before): int
    {
        $deleted = Cheater::query()->where('added', '<', $before)->delete();

        return is_int($deleted) ? $deleted : 0;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function insertCheater(array $row): bool
    {
        return Cheater::query()->insert($row);
    }

    /**
     * Most recent cheater row id for user+torrent added after $after.
     */
    public function findRecentCheaterId(int $userId, int $torrentId, string $after): int|string|null
    {
        $id = Cheater::query()
            ->where('userid', $userId)
            ->where('torrentid', $torrentId)
            ->where('added', '>', $after)
            ->value('id');

        return is_int($id) || is_string($id) || $id === null ? $id : null;
    }

    /**
     * Repeat-offence marker: hit+1, dealtwith reset.
     */
    public function incrementCheaterHit(int $id): int
    {
        return Cheater::query()->where('id', $id)->update([
            'hit' => DB::raw('hit + 1'),
            'dealtwith' => 0,
        ]);
    }
}
