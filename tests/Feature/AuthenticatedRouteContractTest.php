<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Authenticated GET route contract (wave-3): LegacySmokeTest covers public
 * pages and auth redirects, but nothing asserts the authenticated legacy
 * surface stays non-500 — exactly the regression class the pre-release e2e
 * harness probed manually. Every pinned GET route must answer for a
 * logged-in staff fixture user with a non-5xx status. 200/302/403/404 are
 * all acceptable contract answers (permission and fixture-dependent);
 * a 500 means the rewriter or controller broke.
 */
#[TestCategory(TestCategory::FEATURE)]
final class AuthenticatedRouteContractTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const GET_ROUTES = [
        '/index.php', '/torrents.php', '/forums.php', '/offers.php',
        '/messages.php', '/usercp.php', '/mybonus.php', '/attendance.php',
        '/topten.php', '/shoutbox.php', '/latestcomments.php', '/faq.php',
        '/rules.php', '/aboutnexus.php', '/polloverview.php', '/staff.php',
        '/log.php', '/complains.php', '/bookmarks.php', '/friends.php',
        '/invite.php', '/getrss.php', '/userdetails.php?id=1',
        '/details.php?id=1', '/upload.php', '/settings.php',
    ];

    public function test_authenticated_get_routes_do_not_500(): void
    {
        $user = \App\Models\User::query()->where('class', '>=', 12)->first()
            ?? \App\Models\User::query()->first();
        if (! $user) {
            self::markTestSkipped('no fixture user available');
        }

        $failures = [];
        foreach (self::GET_ROUTES as $path) {
            $response = $this->actingAs($user, 'nexus-web')->get($path);
            $status = $response->getStatusCode();
            if ($status >= 500) {
                $failures[] = "{$path} → {$status}";
            }
        }

        self::assertSame([], $failures, "authenticated GET routes returning 5xx:\n".implode("\n", $failures));
    }
}
