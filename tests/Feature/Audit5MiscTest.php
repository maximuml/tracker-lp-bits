<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Repositories\RegImageRepository;
use App\Repositories\UserRepository;
use App\Services\Captcha\Drivers\ImageCaptchaDriver;
use App\Support\HeaderBag;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Audit wave 5 misc regressions (N10/N11).
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class Audit5MiscTest extends TestCase
{
    use DatabaseTransactions;

    public function test_password_reset_revokes_sanctum_tokens(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $user->createToken('cli');
        $this->assertSame(1, $user->tokens()->count());

        app(UserRepository::class)->resetPassword($user->id, 'N3wPassw0rd!', 'N3wPassw0rd!');

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_captcha_hash_is_not_derived_from_answer(): void
    {
        $driver = new ImageCaptchaDriver([], new HeaderBag, app(RegImageRepository::class));
        $imagehash = $driver->issue();

        $row = app(RegImageRepository::class)->findAnswerByHash($imagehash);
        $this->assertNotNull($row);
        // Audit5 N10: the identifier must not be a fast hash of the answer.
        $this->assertNotSame(hash('xxh128', (string) $row), $imagehash);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $imagehash);
    }
}
