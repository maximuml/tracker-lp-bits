<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\CommentType;
use App\Models\Comment;
use App\Models\Offer;
use App\Models\Torrent;
use App\Models\User;
use App\Support\RowLocks;
use App\Support\UserPartitionSync;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CommentRepository
{
    /**
     * @return ?array<int|string, mixed>
     */
    public function getParent(int $parentId, string $type): ?array
    {
        $row = match ($type) {
            'torrent' => Torrent::query()->where('id', $parentId)->select(['name', 'owner'])->first(),
            'offer' => Offer::query()->where('id', $parentId)->select(['name', 'userid as owner'])->first(),
            default => DB::table('requests')->where('id', $parentId)->selectRaw('request as name, userid as owner')->first(),
        };

        if ($row === null) {
            return null;
        }

        return $row instanceof Model ? $row->toArray() : (array) $row;
    }

    /**
     * @return array<int, array{id: int|string, parent_type: string|null, parent_id: int|string|null, anonymous: int|string, user: int|string, avatar: string|null, added: string, text: string, username: string|null, parent_name: string|null, ...}>
     */
    public function getLatest(int $limit, int $offset): array
    {
        return DB::table('comments as c')
            ->leftJoin('users as u', 'c.user', '=', 'u.id')
            ->leftJoin('torrents as t', 'c.torrent', '=', 't.id')
            ->leftJoin('offers as o', 'c.offer', '=', 'o.id')
            ->orderByDesc('c.id')
            ->offset($offset)
            ->limit($limit)
            ->selectRaw('c.*, u.username, u.avatar, COALESCE(t.name, o.name) as parent_name, CASE WHEN c.torrent > 0 THEN "torrent" WHEN c.offer > 0 THEN "offer" ELSE NULL END as parent_type, COALESCE(c.torrent, c.offer) as parent_id')
            ->get()
            ->map(function (\stdClass $row): array {
                /** @var array{id: int|string, parent_type: string|null, parent_id: int|string|null, anonymous: int|string, user: int|string, avatar: string|null, added: string, text: string, username: string|null, parent_name: string|null, ...} */
                return (array) $row;
            })
            ->all();
    }

    public function countLatest(): int
    {
        return (int) DB::table('comments')->count();
    }

    /**
     * @return ?array<int|string, mixed>
     */
    public function getQuote(int $commentId, string $type, int $parentId): ?array
    {
        $row = DB::table('comments')
            ->leftJoin('users', 'comments.user', '=', 'users.id')
            ->where('comments.id', $commentId)
            ->where('comments.'.Comment::TYPE_MAPS[$type]['foreign_key'], $parentId)
            ->select('comments.text', 'comments.user', 'comments.anonymous', 'users.username')
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * @return ?array<int|string, mixed>
     */
    public function getForEdit(int $commentId, string $type): ?array
    {
        $query = DB::table('comments as c');

        if ($type == 'torrent') {
            $query = $query->join('torrents as t', 'c.torrent', '=', 't.id')
                ->where('c.id', $commentId)
                ->select('c.*', 't.name', 't.id as parent_id');
        } elseif ($type == 'offer') {
            $query = $query->join('offers as o', 'c.offer', '=', 'o.id')
                ->where('c.id', $commentId)
                ->select('c.*', 'o.name', 'o.id as parent_id');
        } else {
            $query = $query->join('requests as r', 'c.request', '=', 'r.id')
                ->where('c.id', $commentId)
                ->select('c.*', 'r.request as name', 'r.id as parent_id');
        }

        $row = $query->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * @return ?array<int|string, mixed>
     */
    public function getForDelete(int $commentId, string $type): ?array
    {
        $row = DB::table('comments')
            ->where('id', $commentId)
            ->selectRaw("{$type} as pid, user") // @phpstan-ignore argument.type
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * @return ?array<int|string, mixed>
     */
    public function getForViewOriginal(int $commentId, string $type): ?array
    {
        $query = DB::table('comments as c');

        if ($type == 'torrent') {
            $query = $query->join('torrents as t', 'c.torrent', '=', 't.id')
                ->where('c.id', $commentId)
                ->select('c.*', 't.name');
        } elseif ($type == 'offer') {
            $query = $query->join('offers as o', 'c.offer', '=', 'o.id')
                ->where('c.id', $commentId)
                ->select('c.*', 'o.name');
        } else {
            $query = $query->join('requests as r', 'c.request', '=', 'r.id')
                ->where('c.id', $commentId)
                ->select('c.*', 'r.request as name');
        }

        $row = $query->first();

        return $row === null ? null : (array) $row;
    }

    public function getCommentPmSetting(int $userId): bool
    {
        return (bool) User::query()->where('id', $userId)->value('commentpm');
    }

    /**
     * Fetch a paginated list of comments for the given parent and type.
     *
     * @return LengthAwarePaginator<int, Comment>
     */
    public function getList(Request $request, User $user)
    {
        $typeRaw = $request->input('type', CommentType::TORRENT->value);
        $type = is_scalar($typeRaw) ? (string) $typeRaw : CommentType::TORRENT->value;
        $parentIdRaw = $request->input('parent_id', 0);
        $parentId = is_numeric($parentIdRaw) ? (int) $parentIdRaw : 0;

        $query = Comment::query()->with(['create_user', 'update_user']);

        $typeMap = Comment::TYPE_MAPS[$type] ?? null;
        if ($typeMap !== null) {
            foreach (Comment::TYPE_MAPS as $key => $value) {
                if ($type === $key) {
                    $query->where($value['foreign_key'], $parentId);
                } else {
                    $query->where($value['foreign_key'], 0);
                }
            }
        } else {
            $query->where('torrent', 0)->where('offer', 0);
        }

        return $query->orderBy('id', 'desc')->paginate(is_numeric($perPage = $request->input('per_page', 20)) ? (int) $perPage : 20);
    }

    public function create(int $parentId, string $type, string $text, int $userId, bool $anonymous = false): int
    {
        return DB::transaction(function () use ($parentId, $type, $text, $userId, $anonymous) {
            $parentTable = match ($type) {
                'torrent' => 'torrents',
                'offer' => 'offers',
                default => 'requests',
            };
            RowLocks::acquire(['users' => $userId, $parentTable => $parentId]);
            $now = Carbon::now();

            if ($type == 'torrent') {
                $comment = Comment::create([
                    'user' => $userId,
                    'torrent' => $parentId,
                    'added' => $now,
                    'text' => $text,
                    'ori_text' => $text,
                    'anonymous' => $anonymous,
                ]);
                Torrent::query()->where('id', $parentId)->increment('comments');
            } elseif ($type == 'offer') {
                $comment = Comment::create([
                    'user' => $userId,
                    'offer' => $parentId,
                    'added' => $now,
                    'text' => $text,
                    'ori_text' => $text,
                    'anonymous' => $anonymous,
                ]);
                Offer::query()->where('id', $parentId)->increment('comments');
            } else {
                $id = (int) DB::table('comments')->insertGetId([
                    'user' => $userId,
                    'request' => $parentId,
                    'added' => $now->toDateTimeString(),
                    'text' => $text,
                    'ori_text' => $text,
                    'anonymous' => $anonymous,
                ]);
                DB::table('requests')->where('id', $parentId)->increment('comments');
                $comment = (object) ['id' => $id];
            }

            User::query()->where('id', $userId)->update(['last_comment' => $now]);

            UserPartitionSync::sync($userId, ['last_comment' => $now]);

            return (int) $comment->id;
        }, RowLocks::ATTEMPTS);
    }

    public function update(int $commentId, string $text, int $editedBy): void
    {
        Comment::query()->where('id', $commentId)->update([
            'text' => $text,
            'editdate' => Carbon::now(),
            'editedby' => $editedBy,
        ]);
    }

    public function delete(int $commentId, string $type, int $parentId): bool
    {
        return (bool) DB::transaction(function () use ($commentId, $type, $parentId) {
            $deleted = Comment::query()->where('id', $commentId)->delete();

            if ($deleted) {
                if ($type == 'torrent') {
                    Torrent::query()->where('id', $parentId)->update(['comments' => DB::raw('GREATEST(CAST(comments AS SIGNED) - 1, 0)')]);
                } elseif ($type == 'offer') {
                    Offer::query()->where('id', $parentId)->update(['comments' => DB::raw('GREATEST(CAST(comments AS SIGNED) - 1, 0)')]);
                } else {
                    DB::table('requests')->where('id', $parentId)->update(['comments' => DB::raw('GREATEST(CAST(comments AS SIGNED) - 1, 0)')]);
                }
            }

            return $deleted;
        });
    }

    /**
     * @param  array<int, string>  $columns
     */
    public function findById(int $id, array $columns = ['*']): ?Comment
    {
        return Comment::query()->find($id, $columns);
    }

    /**
     * @param  array<int>  $offerIds
     */
    public function deleteForOffers(array $offerIds): int
    {
        $deleted = Comment::query()->whereIn('offer', $offerIds)->delete();

        return is_int($deleted) ? $deleted : 0;
    }

    /**
     * Comment counts grouped by torrent for the batch refresh job.
     *
     * @param  array<int, int>  $torrentIds
     * @return Collection<int, array{torrent: int, c: int}>
     */
    public function countByTorrent(array $torrentIds): Collection
    {
        /** @var Collection<int, array{torrent: int, c: int}> */
        return Comment::query()
            ->toBase()
            ->selectRaw('torrent, COUNT(*) AS c')
            ->whereIn('torrent', $torrentIds)
            ->groupBy(['torrent'])
            ->get()
            ->map(fn ($row) => (array) $row);
    }
}
