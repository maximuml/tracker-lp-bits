<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\DTOs\Auth\ActorContext;
use App\Models\User;
use App\Services\UsercpPageService;
use App\ViewModels\Usercp\UsercpForumSection;
use App\ViewModels\Usercp\UsercpHomeSection;
use App\ViewModels\Usercp\UsercpPersonalSection;
use App\ViewModels\Usercp\UsercpSecuritySection;
use App\ViewModels\Usercp\UsercpTrackerSection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Redis;
use Tests\Attributes\TestCategory;
use Tests\Concerns\MakesCurrentUser;
use Tests\Concerns\SeedsLegacySettings;
use Tests\Support\FakeUsercpForumBuilder;
use Tests\Support\FakeUsercpHomeBuilder;
use Tests\Support\FakeUsercpPersonalBuilder;
use Tests\Support\FakeUsercpSecurityBuilder;
use Tests\Support\FakeUsercpTrackerBuilder;
use Tests\TestCase;

/**
 * Unit tests for UsercpPageService.
 *
 * Covers build() action dispatch, default/unknown action routing,
 * top-level key structure, and the actor/user-info boundary. Section-content
 * behavior is covered by the dedicated builder tests; the builders are faked
 * here so their mutation coverage is not executed repeatedly by this
 * dispatcher-level test.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class UsercpPageServiceTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCurrentUser;
    use SeedsLegacySettings;

    private UsercpPageService $service;

    private ActorContext $actor;

    private FakeUsercpHomeBuilder $homeBuilder;

    private FakeUsercpPersonalBuilder $personalBuilder;

    private FakeUsercpTrackerBuilder $trackerBuilder;

    private FakeUsercpForumBuilder $forumBuilder;

    private FakeUsercpSecurityBuilder $securityBuilder;

    private int $userId = 123;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection()->flushdb();

        $this->setCurrentUser();
    }

    private function makeService(): UsercpPageService
    {
        return new UsercpPageService(
            $this->actor,
            $this->homeBuilder,
            $this->personalBuilder,
            $this->trackerBuilder,
            $this->forumBuilder,
            $this->securityBuilder,
        );
    }

    /** @param  array<string, mixed>  $overrides */
    private function setCurrentUser(array $overrides = []): void
    {
        $this->actor = $this->actor(array_merge([
            'id' => $this->userId,
            'username' => 'testuser',
            'class' => 1,
            'email' => 'testuser@test.com',
            'passkey' => str_pad('1', 32, '0'),
            'avatar' => '',
            'invites' => 5,
            'seedbonus' => '100.0',
            'added' => now()->subDays(30)->toDateTimeString(),
            'ip' => '127.0.0.1',
            'notifs' => '',
            'privacy' => 1,
            'stylesheet' => 1,
        ], $overrides));

        $this->homeBuilder = new FakeUsercpHomeBuilder;
        $this->personalBuilder = new FakeUsercpPersonalBuilder;
        $this->trackerBuilder = new FakeUsercpTrackerBuilder;
        $this->forumBuilder = new FakeUsercpForumBuilder;
        $this->securityBuilder = new FakeUsercpSecurityBuilder;
        $this->service = $this->makeService();
    }

    /** @param  array<string, mixed>  $values */
    private function seedSettings(array $values = []): void
    {
        $this->seedTestSettings(array_merge([
            'SITENAME' => 'Test Site',
        ], $values));
    }

    // ─── Instantiation ────────────────────────────────────────────────

    public function test_can_instantiate_service(): void
    {
        $service = $this->makeService();

        $this->assertInstanceOf(UsercpPageService::class, $service);
    }

    // ─── build() top-level structure ──────────────────────────────────

    public function test_build_returns_expected_top_level_keys(): void
    {
        $this->seedSettings();

        $result = $this->service->build('forum', '')->toArray();

        $this->assertArrayHasKey('curUser', $result);
        $this->assertArrayHasKey('userInfo', $result);
        $this->assertArrayHasKey('siteName', $result);
        $this->assertArrayHasKey('action', $result);
        $this->assertArrayHasKey('type', $result);
        $this->assertArrayHasKey('contentWidth', $result);
    }

    public function test_build_returns_action_type_site_name_and_content_width(): void
    {
        $this->seedSettings(['SITENAME' => 'Mutation Site']);

        $result = $this->service->build('personal', 'edit')->toArray();

        $this->assertSame('personal', $result['action']);
        $this->assertSame('edit', $result['type']);
        $this->assertSame('Mutation Site', $result['siteName']);
        $this->assertSame('737', $result['contentWidth']);
    }

    public function test_build_returns_user_info_from_actor(): void
    {
        $this->seedSettings();

        $result = $this->service->build('forum', '')->toArray();

        $this->assertInstanceOf(User::class, $result['userInfo']);
        $this->assertSame($this->userId, $result['userInfo']->id);
        $this->assertSame('testuser', $result['userInfo']->username);
        $this->assertSame('testuser@test.com', $result['userInfo']->email);
    }

    public function test_build_returns_actor_legacy_array_as_cur_user(): void
    {
        $this->seedSettings();
        $this->setCurrentUser(['invites' => 7, 'seedbonus' => '222.5']);

        $result = $this->service->build('forum', '')->toArray();

        $this->assertSame($this->userId, $result['curUser']['id']);
        $this->assertSame(7, $result['curUser']['invites']);
        $this->assertSame('222.5', $result['curUser']['seedbonus']);
    }

    // ─── build() action dispatch ──────────────────────────────────────

    public function test_build_dispatches_each_action_to_matching_builder(): void
    {
        $this->seedSettings();

        $expectations = [
            'personal' => [UsercpPersonalSection::class, 'personal'],
            'tracker' => [UsercpTrackerSection::class, 'tracker'],
            'forum' => [UsercpForumSection::class, 'forum'],
            'security' => [UsercpSecuritySection::class, 'security'],
        ];

        foreach ($expectations as $action => [$sectionClass, $key]) {
            $result = $this->service->build($action, '')->toArray();

            $this->assertInstanceOf($sectionClass, $result[$key]);
            foreach (['personal', 'tracker', 'forum', 'security', 'home'] as $sectionKey) {
                if ($sectionKey !== $key) {
                    $this->assertNull($result[$sectionKey], $action.' unexpectedly populated '.$sectionKey);
                }
            }
        }

        $this->assertCount(1, $this->personalBuilder->calls());
        $this->assertCount(1, $this->trackerBuilder->calls());
        $this->assertCount(1, $this->forumBuilder->calls());
        $this->assertCount(1, $this->securityBuilder->calls());
        $this->assertSame([], $this->homeBuilder->calls());
    }

    public function test_build_security_forwards_type_to_builder(): void
    {
        $this->seedSettings();

        $result = $this->service->build('security', 'save')->toArray();

        $this->assertInstanceOf(UsercpSecuritySection::class, $result['security']);
        $this->assertSame([['actorId' => $this->userId, 'type' => 'save']], $this->securityBuilder->calls());
        $this->assertTrue($result['security']->isConfirm);
    }

    // ─── build() home/default routing ─────────────────────────────────

    public function test_build_unknown_action_returns_home_section(): void
    {
        $this->seedSettings();

        $result = $this->service->build('unknown', '')->toArray();

        $this->assertInstanceOf(UsercpHomeSection::class, $result['home']);
        $this->assertSame([['actorId' => $this->userId, 'userInfoId' => $this->userId]], $this->homeBuilder->calls());
        $this->assertSame([], $this->personalBuilder->calls());
        $this->assertSame([], $this->trackerBuilder->calls());
        $this->assertSame([], $this->forumBuilder->calls());
        $this->assertSame([], $this->securityBuilder->calls());
    }

    public function test_build_home_action_uses_same_default_builder_path(): void
    {
        $this->seedSettings();

        $result = $this->service->build('home', '')->toArray();

        $this->assertInstanceOf(UsercpHomeSection::class, $result['home']);
        $this->assertCount(1, $this->homeBuilder->calls());
    }
}
