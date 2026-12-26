<?php

declare(strict_types=1);

namespace Tests\Integration\Repositories;

use App\Models\User;
use App\Repositories\UserAccountRepository;
use App\Repositories\UserCleanupRepository;
use App\Services\PasskeyUserLookup;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * D-02 regression: the passkey lookup caches the user row — enabled
 * flag included — for an hour, so every disable/enable write path must
 * invalidate it or a banned user keeps announcing until the TTL.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class UserAccountRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    private function primedPasskeyKey(User $user): string
    {
        $key = PasskeyUserLookup::userCacheKey((string) $user->passkey, 'content');
        Cache::put($key, ['id' => $user->id, 'enabled' => true], 3600);

        return $key;
    }

    public function test_enabled_flip_via_update_by_id_clears_passkey_cache(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $key = $this->primedPasskeyKey($user);
        $this->assertNotNull(Cache::get($key));

        app(UserAccountRepository::class)->updateById((int) $user->id, ['enabled' => false]);

        $this->assertNull(Cache::get($key));
    }

    public function test_unrelated_update_keeps_passkey_cache(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $key = $this->primedPasskeyKey($user);

        app(UserAccountRepository::class)->updateById((int) $user->id, ['invites' => 7]);

        $this->assertNotNull(Cache::get($key));
    }

    public function test_batch_disable_clears_passkey_cache(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $key = $this->primedPasskeyKey($user);

        app(UserCleanupRepository::class)->disableUsers([(int) $user->id]);

        $this->assertNull(Cache::get($key));
    }

    public function test_mod_comment_disable_clears_passkey_cache(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $key = $this->primedPasskeyKey($user);

        $user->updateWithModComment(['enabled' => false], 'test disable');

        $this->assertNull(Cache::get($key));
    }
}
