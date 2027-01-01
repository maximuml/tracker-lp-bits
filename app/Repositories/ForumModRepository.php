<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\ForumMod;
use Illuminate\Support\Facades\DB;

class ForumModRepository extends BaseRepository
{
    /** @return  array<int, array<int>> */
    public function getModeratorArray(): array
    {
        $array = [];
        foreach (DB::table('forummods')->orderBy('forumid')->get(['forumid', 'userid']) as $row) {
            /** @var array<string, mixed> $row */
            $row = (array) $row;
            if (! is_numeric($row['forumid'] ?? null) || ! is_numeric($row['userid'] ?? null)) {
                continue;
            }
            $array[(int) $row['forumid']][] = (int) $row['userid'];
        }

        return $array;
    }

    public function isModeratorOfForum(int $forumId, int $userId): bool
    {
        return ForumMod::query()
            ->where('forumid', $forumId)
            ->where('userid', $userId)
            ->exists();
    }
}
