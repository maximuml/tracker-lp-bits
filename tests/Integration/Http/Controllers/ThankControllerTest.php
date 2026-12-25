<?php

declare(strict_types=1);

namespace Tests\Integration\Http\Controllers;

use App\Contracts\BonusLedgerServiceInterface;
use App\Http\Controllers\ThankController;
use App\Http\Requests\ThankRequest;
use App\Models\Thank;
use App\Models\Torrent;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\Support\FakeBonusLedgerService;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION, TestCategory::MUTATION)]
final class ThankControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BonusLedgerServiceInterface::class, new FakeBonusLedgerService);
        config(['scout.driver' => 'null']);
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('thanks')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    public function test_index_returns_paginated_thanks_for_torrent(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create();

        Thank::query()->create([
            'userid' => $user->id,
            'torrentid' => $torrent->id,
        ]);

        $this->assertInstanceOf(User::class, $user);
        $this->actingAs($user);
        $controller = app(ThankController::class);
        $request = Request::create('/api/thanks', 'GET', ['torrent_id' => $torrent->id]);
        app()->instance('request', $request);

        $result = $controller->index($request);

        $this->assertSame(0, $result['ret']);
        $this->assertArrayHasKey('data', $result['data']);
    }

    public function test_index_returns_empty_for_torrent_without_thanks(): void
    {
        $user = User::factory()->create();
        $this->assertInstanceOf(User::class, $user);
        $this->actingAs($user);
        $torrent = Torrent::factory()->create();
        $this->assertInstanceOf(Torrent::class, $torrent);
        $controller = app(ThankController::class);
        $request = Request::create('/api/thanks', 'GET', ['torrent_id' => $torrent->id]);
        app()->instance('request', $request);

        $result = $controller->index($request);

        $this->assertSame(0, $result['ret']);
    }

    public function test_store_thanks_a_torrent(): void
    {
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create([
            'owner' => $owner->id,
            'sp_state' => 1,
        ]);

        Auth::shouldReceive('user')->andReturn($user);

        $controller = app(ThankController::class);
        $request = ThankRequest::create('/api/thanks', 'POST', ['torrent_id' => $torrent->id]);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        $request->validateResolved();
        app()->instance('request', $request);

        $result = $controller->store($request);

        $this->assertSame(0, $result['ret']);
        $this->assertArrayHasKey('data', $result['data']);
    }
}
