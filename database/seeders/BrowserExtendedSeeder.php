<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Forum;
use App\Models\Poll;
use App\Models\Post;
use App\Models\Topic;
use App\Models\Torrent;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Extended browser fixture data: 30 users + 30 torrents with bbcode
 * mediainfo descriptions, comments, forum activity, offers, news and a
 * poll — the dataset behind the extended pre-release e2e coverage
 * (torrent lifecycle, interactions, staff flows, pagination). Idempotent
 * like BrowserSmokeSeeder: marker-based checks, nothing is duplicated.
 */
class BrowserExtendedSeeder extends Seeder
{
    private const MARKER = 'e2e-ext';

    public function run(): void
    {
        Settings::saveBatch('main', ['showlastxtorrents' => 'yes']);
        Settings::resetCache();

        /** @var User $owner */
        $owner = User::query()->where('username', 'sysop')->first()
            ?? User::query()->first()
            ?? User::factory()->create();

        $users = $this->seedUsers();
        $torrents = $this->seedTorrents($owner, $users);
        $this->seedComments($torrents, $users);
        $this->seedForumActivity($owner, $users);
        $this->seedOffers($users);
        $this->seedNewsAndPoll($owner);
    }

    /**
     * @return list<User>
     */
    private function seedUsers(): array
    {
        $users = [];
        for ($index = 1; $index <= 30; $index++) {
            $username = sprintf('%s-user%02d', self::MARKER, $index);
            /** @var User $user */
            $user = User::query()->where('username', $username)->first();
            if (! $user instanceof User) {
                /** @var User $created */
                $created = User::factory()->create([
                    'username' => $username,
                    'email' => $username.'@example.com',
                    'class' => $index % 6 + 1,
                    'seedbonus' => 500 + $index * 100,
                    'uploaded' => 1024 * 1024 * $index * 100,
                    'downloaded' => 1024 * 1024 * $index * 40,
                    'added' => now()->subDays(60 - $index)->toDateTimeString(),
                    'last_access' => now()->subHours($index)->toDateTimeString(),
                ]);
                $user = $created;
            }
            $users[] = $user;
        }

        return $users;
    }

    /**
     * @param  list<User>  $users
     * @return list<Torrent>
     */
    private function seedTorrents(User $owner, array $users): array
    {
        /** @var Category|null $category */
        $category = Category::query()->first();
        if ($category === null) {
            return [];
        }

        $mediaInfo = "[quote]General\nComplete name : concert.proshot.mkv\nFormat : Matroska\nFile size : 4.37 GiB\nDuration : 1 h 38 min\n\nVideo\nCodec : H.264\nBit rate : 5 500 kb/s\nWidth : 1 920 pixels\nHeight : 1 080 pixels\n\nAudio\nCodec : FLAC\nBit rate : 1 024 kb/s\nChannel(s) : 2 channels[/quote]";

        $torrents = [];
        for ($index = 1; $index <= 30; $index++) {
            $name = sprintf('%s Torrent %02d - Live at the Hall', self::MARKER, $index);
            /** @var Torrent|null $existing */
            $existing = Torrent::query()->where('name', $name)->first();
            if ($existing instanceof Torrent) {
                $torrents[] = $existing;

                continue;
            }
            $uploader = $index % 3 === 0 ? $owner : $users[$index % count($users)];
            $torrents[] = Torrent::withoutSyncingToSearch(
                fn () => Torrent::factory()->owner($uploader)->create([
                    'name' => $name,
                    'category' => $category->id,
                    'small_descr' => 'Fixture torrent '.$index,
                    'size' => 1024 * 1024 * (1000 + $index * 137),
                    'seeders' => 3 + $index % 7,
                    'leechers' => $index % 4,
                    'times_completed' => 5 + $index,
                    'added' => now()->subDays(31 - $index)->toDateTimeString(),
                ]),
            );
        }

        foreach ($torrents as $pos => $torrent) {
            if (! DB::table('torrent_extras')->where('torrent_id', $torrent->id)->exists()) {
                $index = $pos + 1;
                DB::table('torrent_extras')->insert([
                    'torrent_id' => $torrent->id,
                    'descr' => "[b]Live recording[/b] — fixture torrent {$index}.\n\n[list=1][*]Intro[*]Main set[*]Encore[/list]",
                    'media_info' => $mediaInfo,
                ]);
            }
        }

        return $torrents;
    }

    /**
     * @param  list<Torrent>  $torrents
     * @param  list<User>  $users
     */
    private function seedComments(array $torrents, array $users): void
    {
        foreach (array_slice($torrents, 0, 5) as $pos => $torrent) {
            for ($index = 0; $index < 3; $index++) {
                $text = sprintf('%s comment %d on torrent %d', self::MARKER, $index + 1, $pos + 1);
                $exists = DB::table('comments')
                    ->where('torrent', $torrent->id)
                    ->where('text', 'like', self::MARKER.'%')
                    ->exists();
                if ($exists) {
                    continue;
                }
                DB::table('comments')->insert([
                    'user' => $users[($pos + $index) % count($users)]->id,
                    'torrent' => $torrent->id,
                    'added' => now()->subHours($index + 1)->toDateTimeString(),
                    'text' => $text.' — great recording quality, thanks for sharing!',
                    'ori_text' => $text,
                ]);
            }
            DB::table('torrents')->where('id', $torrent->id)->update(['comments' => 3]);
        }
    }

    /**
     * @param  list<User>  $users
     */
    private function seedForumActivity(User $owner, array $users): void
    {
        $markerSubject = self::MARKER.' forum thread';
        if (DB::table('topics')->where('subject', 'like', $markerSubject.'%')->exists()) {
            return;
        }
        /** @var Forum|null $forum */
        $forum = Forum::query()->first();
        if ($forum === null) {
            return;
        }
        for ($index = 1; $index <= 5; $index++) {
            /** @var Topic $topic */
            $topic = Topic::factory()->forum($forum)->author($users[$index % count($users)])->create([
                'subject' => $markerSubject.' '.$index,
            ]);
            /** @var Post $firstPost */
            $firstPost = Post::factory()->topic($topic)->author($users[$index % count($users)])->create([
                'body' => self::MARKER.' opening post of thread '.$index,
            ]);
            /** @var Post $reply */
            $reply = Post::factory()->topic($topic)->author($owner)->create([
                'body' => self::MARKER.' staff reply in thread '.$index,
            ]);
            $topic->update(['firstpost' => $firstPost->id, 'lastpost' => $reply->id]);
        }
    }

    /**
     * @param  list<User>  $users
     */
    private function seedOffers(array $users): void
    {
        $markerName = self::MARKER.' offer';
        if (DB::table('offers')->where('name', 'like', $markerName.'%')->exists()) {
            return;
        }
        for ($index = 1; $index <= 3; $index++) {
            DB::table('offers')->insert([
                'userid' => $users[$index]->id,
                'name' => $markerName.' '.$index,
                'descr' => 'Looking for the complete soundboard recording — fixture offer '.$index,
                'added' => now()->subDays($index)->toDateTimeString(),
                'category' => optional(Category::query()->first())->id ?? 0,
                'comments' => 0,
                'allowed' => 0,
            ]);
        }
    }

    private function seedNewsAndPoll(User $owner): void
    {
        $markerTitle = self::MARKER.' news';
        if (! DB::table('news')->where('title', 'like', $markerTitle.'%')->exists()) {
            DB::table('news')->insert([
                'userid' => $owner->id,
                'added' => now()->toDateTimeString(),
                'title' => $markerTitle.' — extended fixture release',
                'body' => 'The tracker is running the extended e2e fixture set. All systems operational.',
            ]);
        }
        if (! DB::table('polls')->exists()) {
            Poll::factory()->create([
                'question' => self::MARKER.' poll: favourite recording type?',
                'option0' => 'Pro Shot',
                'option1' => 'Soundboard',
                'option2' => 'Audience',
            ]);
        }
    }
}
