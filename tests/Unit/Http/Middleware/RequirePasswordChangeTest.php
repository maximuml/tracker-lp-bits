<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\RequirePasswordChange;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::PURE_UNIT)]
final class RequirePasswordChangeTest extends TestCase
{
    private function flaggedUser(): User
    {
        $user = new User;
        $user->id = 1;
        $user->username = 'flagged';
        $user->must_change_password = 1;

        return $user;
    }

    private function runMiddleware(string $path): Response
    {
        Auth::guard('nexus-web')->setUser($this->flaggedUser());
        $request = Request::create($path, 'POST');

        return (new RequirePasswordChange)->handle($request, fn () => new Response('passed'));
    }

    public function test_web_usercp_security_paths_are_exempt(): void
    {
        // Audit5 N01: the modern password-change form posts here — a
        // flagged user locked out of it can never clear the flag.
        foreach (['/web/usercp/security', '/web/usercp/security/confirm'] as $path) {
            $response = $this->runMiddleware($path);
            $this->assertSame('passed', $response->getContent(), $path.' must be exempt');
        }
    }

    public function test_other_paths_still_redirect(): void
    {
        $response = $this->runMiddleware('/web/torrents');
        $this->assertTrue($response->isRedirect());
    }
}
