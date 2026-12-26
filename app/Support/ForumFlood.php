<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class ForumFlood
{
    private const WINDOW_SECONDS = 10;

    /**
     * Seconds the user still has to wait before posting. Call it with the
     * user row locked, otherwise parallel requests all read the old value.
     */
    public static function secondsLeft(int $userId): int
    {
        $lastPost = DB::table('users')->where('id', $userId)->value('last_post');
        if (! is_string($lastPost) || $lastPost === '') {
            return 0;
        }

        return max(0, self::WINDOW_SECONDS - (time() - (int) strtotime($lastPost)));
    }
}
