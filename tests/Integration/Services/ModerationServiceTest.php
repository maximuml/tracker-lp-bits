<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Enums\UserClass;
use App\Exceptions\InsufficientPermissionException;
use App\Models\User;
use App\Services\ModerationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * ModerationService::checkPermission is the class-hierarchy gate behind
 * every moderation action: staff may not act on peers of equal or higher
 * class, actions require the configured minimum class, and self-actions
 * depend on the allowSelf flag. Nothing exercised the denial paths —
 * dropping the throw or flipping the OR to AND silently opened the gate.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class ModerationServiceTest extends TestCase
{
    use DatabaseTransactions;

    private ModerationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(ModerationService::class);
    }

    private function user(int $class): User
    {
        /** @var User $user */
        $user = User::factory()->create(['class' => $class]);

        return $user;
    }

    public function test_staff_can_act_on_lower_class_user(): void
    {
        $operator = $this->user(UserClass::ADMINISTRATOR->value);
        $target = $this->user(UserClass::USER->value);

        $result = $this->service->updateUploadPrivileges($operator, $target, false);

        $this->assertTrue((bool) $result);
        $this->assertSame(0, (int) DB::table('users')->where('id', $target->id)->value('uploadpos'));
    }

    public function test_below_required_class_is_denied_even_on_lower_target(): void
    {
        // authority.prfmanage requires MODERATOR (13): an UPLOADER (12)
        // must be refused even against a PEASANT target — an OR-to-AND
        // flip in checkPermission opens this gate.
        $operator = $this->user(UserClass::UPLOADER->value);
        $target = $this->user(UserClass::PEASANT->value);

        $this->expectException(InsufficientPermissionException::class);
        $this->service->updateUploadPrivileges($operator, $target, false);
    }

    public function test_equal_class_target_is_denied(): void
    {
        $operator = $this->user(UserClass::MODERATOR->value);
        $target = $this->user(UserClass::MODERATOR->value);

        $this->expectException(InsufficientPermissionException::class);
        $this->service->updateUploadPrivileges($operator, $target, false);
    }

    public function test_higher_class_target_is_denied(): void
    {
        $operator = $this->user(UserClass::MODERATOR->value);
        $target = $this->user(UserClass::SYSOP->value);

        $this->expectException(InsufficientPermissionException::class);
        $this->service->updateUploadPrivileges($operator, $target, false);
    }

    public function test_self_action_allowed_when_allow_self(): void
    {
        $operator = $this->user(UserClass::ADMINISTRATOR->value);

        $result = $this->service->updateUploadPrivileges($operator, $operator, false);

        $this->assertTrue((bool) $result);
    }

    public function test_self_action_denied_without_allow_self_below_required_class(): void
    {
        // removeLeechWarn passes allowSelf=false: a low-class operator
        // may not clear their own leech warn — this is the throw the
        // Throw-removal mutant deletes.
        $operator = $this->user(UserClass::USER->value);

        $this->expectException(InsufficientPermissionException::class);
        $this->service->removeLeechWarn($operator, $operator->id);
    }

    public function test_self_action_allowed_without_allow_self_when_class_sufficient(): void
    {
        $operator = $this->user(UserClass::MODERATOR->value);
        DB::table('users')->where('id', $operator->id)->update(['leechwarn' => 1]);

        $result = $this->service->removeLeechWarn($operator, $operator->id);

        $this->assertTrue((bool) $result);
        $this->assertSame(0, (int) DB::table('users')->where('id', $operator->id)->value('leechwarn'));
    }

    public function test_null_operator_is_rejected(): void
    {
        $target = $this->user(UserClass::USER->value);

        $this->expectException(\RuntimeException::class);
        $this->service->removeLeechWarn(null, $target->id);
    }

    public function test_forum_post_toggle_actually_writes(): void
    {
        // Regression: 'forumpost'/'uploadpos' were missing from User::$fillable
        // — in production (silently-discarding off) the toggle reported
        // success, wrote the modlog entry, and changed nothing.
        $operator = $this->user(UserClass::ADMINISTRATOR->value);
        $target = $this->user(UserClass::USER->value);

        $this->service->updateForumPost($operator, $target, false);

        $this->assertSame(0, (int) DB::table('users')->where('id', $target->id)->value('forumpost'));
    }

    public function test_self_action_allowed_for_low_class_via_default_allow_self(): void
    {
        // updateUploadPrivileges relies on the allowSelf=true default:
        // a low-class operator may act on themselves even below the
        // prfmanage threshold — flipping the default to false denies this.
        $operator = $this->user(UserClass::USER->value);

        $result = $this->service->updateUploadPrivileges($operator, $operator, false);

        $this->assertTrue((bool) $result);
    }
}
