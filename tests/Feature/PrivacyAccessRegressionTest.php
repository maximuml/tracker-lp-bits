<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\SecureTokenServiceInterface;
use App\Enums\TorrentApprovalStatus;
use App\Enums\UserClass;
use App\Enums\UserPrivacy;
use App\Http\Resources\UserResource;
use App\Models\Comment;
use App\Models\Setting;
use App\Models\Torrent;
use App\Models\TorrentSecret;
use App\Models\User;
use App\Repositories\CommentRepository;
use App\Repositories\UsercpSecurityCommand;
use App\Services\PasswordRecoveryService;
use App\Support\PasswordHasher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class PrivacyAccessRegressionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_strong_privacy_user_is_reduced_to_identity_for_other_viewers(): void
    {
        $owner = $this->makeUser(['privacy' => UserPrivacy::STRONG->value]);
        $viewer = $this->makeUser(['class' => UserClass::USER->value]);

        $this->actingAs($viewer);
        $data = (new UserResource($owner->fresh()))->resolve();
        $this->assertSame(['id', 'username', 'class', 'class_text', 'avatar'], array_keys($data));

        $this->actingAs($owner);
        $this->assertArrayHasKey('uploaded', (new UserResource($owner->fresh()))->resolve());
    }

    public function test_nested_user_in_thanks_api_hides_strong_privacy_stats(): void
    {
        $owner = $this->makeUser(['privacy' => UserPrivacy::STRONG->value]);
        $torrent = $this->makeTorrent($owner, ['approval_status' => TorrentApprovalStatus::ALLOW->value]);
        DB::table('thanks')->insert(['torrentid' => $torrent->id, 'userid' => $owner->id]);
        Sanctum::actingAs($this->makeUser(['class' => UserClass::USER->value]), ['*']);

        $user = $this->getJson('/api/v1/thanks?torrent_id='.$torrent->id)->assertOk()->json('data.data.0.user');

        $this->assertSame($owner->id, $user['id']);
        $this->assertArrayNotHasKey('bonus', $user);
        $this->assertArrayNotHasKey('last_access', $user);
    }

    public function test_password_recovery_revokes_api_tokens(): void
    {
        $user = $this->makeUser();
        $user->createToken('client');
        $token = bin2hex(random_bytes(32));
        app(SecureTokenServiceInterface::class)->store('password_recovery_tokens', $token, ['user_id' => $user->id]);

        app(PasswordRecoveryService::class)->resetPassword((int) $user->id, $token, 'New-Password-123', 'New-Password-123');

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_password_change_revokes_api_tokens_and_resets_tracker_secret(): void
    {
        $user = $this->makeUser();
        $user->createToken('client');
        $hash = PasswordHasher::hash('new-password-123');

        app(UsercpSecurityCommand::class)->updateSecurity((int) $user->id, ['passhash' => $hash], true);

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame($hash, User::query()->whereKey($user->id)->value('passhash'));
        $this->assertSame(1, TorrentSecret::query()->where('uid', $user->id)->whereNull('torrent_id')->count());
    }

    public function test_quote_requires_the_matching_parent(): void
    {
        $author = $this->makeUser();
        $torrent = $this->makeTorrent($author);
        $other = $this->makeTorrent($author);
        $comment = new Comment;
        $comment->forceFill(['user' => $author->id, 'torrent' => $torrent->id, 'added' => now(), 'text' => 'x', 'ori_text' => 'x', 'anonymous' => 1])->save();
        $repository = app(CommentRepository::class);

        $this->assertNull($repository->getQuote((int) $comment->id, 'torrent', (int) $other->id));
        $this->assertSame(1, (int) ($repository->getQuote((int) $comment->id, 'torrent', (int) $torrent->id)['anonymous'] ?? 0));
    }

    public function test_web_quote_masks_anonymous_author(): void
    {
        $author = $this->makeUser();
        $torrent = $this->makeTorrent($author, ['approval_status' => TorrentApprovalStatus::ALLOW->value]);
        $comment = new Comment;
        $comment->forceFill(['user' => $author->id, 'torrent' => $torrent->id, 'added' => now(), 'text' => 'quoted-body', 'ori_text' => 'quoted-body', 'anonymous' => 1])->save();
        $this->actingAs($this->makeUser(['class' => UserClass::USER->value]), 'nexus-web');

        $this->get('/comment/add?type=torrent&pid='.$torrent->id.'&sub=quote&cid='.$comment->id)
            ->assertOk()
            ->assertSee('quoted-body')
            ->assertDontSee('[quote='.$author->username.']', false);
    }

    public function test_unapproved_torrent_actions_are_forbidden(): void
    {
        Setting::query()->updateOrCreate(['name' => 'torrent.approval_status_none_visible'], ['value' => 'no']);
        $this->app->forgetScopedInstances();
        $torrent = $this->makeTorrent($this->makeUser(), ['approval_status' => TorrentApprovalStatus::NONE->value]);
        Sanctum::actingAs($this->makeUser(['class' => UserClass::USER->value]), ['*']);

        $this->getJson('/api/v1/thanks?torrent_id='.$torrent->id)->assertForbidden();
        $this->postJson('/api/v1/thanks', ['torrent_id' => $torrent->id])->assertForbidden();
        $this->postJson('/api/v1/bookmarks', ['torrent_id' => $torrent->id])->assertForbidden();
        $this->getJson('/api/v1/rewards?torrent_id='.$torrent->id)->assertForbidden();
        $this->assertFalse(Gate::forUser($this->makeUser(['class' => UserClass::USER->value]))->allows('comment', $torrent));
    }

    /** @param array<string, mixed> $attributes */
    private function makeUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $this->assertInstanceOf(User::class, $user);

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function makeTorrent(?User $owner = null, array $attributes = []): Torrent
    {
        $torrent = Torrent::factory()->owner($owner ?? $this->makeUser())->create($attributes);
        $this->assertInstanceOf(Torrent::class, $torrent);

        return $torrent;
    }
}
