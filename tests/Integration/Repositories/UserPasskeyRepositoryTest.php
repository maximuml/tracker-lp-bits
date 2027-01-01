<?php

declare(strict_types=1);

namespace Tests\Integration\Repositories;

use App\Models\Passkey;
use App\Models\User;
use App\Repositories\UserPasskeyRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Unit tests for UserPasskeyRepository.
 *
 * Covers insertUserPasskey(), getList(), and delete() — the data-access
 * methods that do not require the WebAuthn library or external HTTP calls.
 *
 * The WebAuthn-dependent methods (getCreateArgs, processCreate, getGetArgs,
 * processGet) are excluded because they require the
 * lbuchs/WebAuthn library and browser interaction.
 *
 * WebAuthn round-trips (processCreate/processGet) need a real authenticator
 * and stay covered at the HTTP layer in tests/Feature/PasskeyAjaxTest.php;
 * getCreateArgs() is pinned there end to end as well.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class UserPasskeyRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    private UserPasskeyRepository $repository;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('user_passkeys')->delete();
        $this->repository = app(UserPasskeyRepository::class);

        /** @var User $user */
        $user = User::factory()->create();
        $this->userId = $user->id;
    }

    public function test_get_list_returns_empty_collection_when_none(): void
    {
        $result = $this->repository->getList($this->userId);

        $this->assertTrue($result->isEmpty());
    }

    public function test_get_list_returns_passkeys_for_user(): void
    {
        $this->insertPasskey($this->userId, 'guid1', 'cred1', 'key1');
        $this->insertPasskey($this->userId, 'guid2', 'cred2', 'key2');

        $result = $this->repository->getList($this->userId);

        $this->assertCount(2, $result);
        $this->assertInstanceOf(Passkey::class, $result[0]);
        $this->assertInstanceOf(Passkey::class, $result[1]);
    }

    public function test_get_list_only_returns_passkeys_for_given_user(): void
    {
        /** @var User $user2 */
        $user2 = User::factory()->create();

        $this->insertPasskey($this->userId, 'guid1', 'cred1', 'key1');
        $this->insertPasskey($user2->id, 'guid2', 'cred2', 'key2');

        $result = $this->repository->getList($this->userId);

        $this->assertCount(1, $result);
        $firstPasskey = $result[0];
        $this->assertNotNull($firstPasskey);
        $this->assertSame('cred1', $firstPasskey->credential_id);
    }

    public function test_delete_removes_passkey_by_credential_id(): void
    {
        $this->insertPasskey($this->userId, 'guid1', 'cred1', 'key1');
        $this->insertPasskey($this->userId, 'guid2', 'cred2', 'key2');

        $deleted = $this->repository->delete($this->userId, 'cred1');

        $this->assertSame(1, (int) $deleted);
        $this->assertSame(1, DB::table('user_passkeys')->where('user_id', $this->userId)->count());
        $this->assertFalse(DB::table('user_passkeys')->where('credential_id', 'cred1')->exists());
    }

    public function test_delete_returns_zero_when_not_found(): void
    {
        $deleted = $this->repository->delete($this->userId, 'nonexistent');

        $this->assertSame(0, (int) $deleted);
    }

    public function test_delete_only_removes_matching_credential_id(): void
    {
        $this->insertPasskey($this->userId, 'guid1', 'cred1', 'key1');
        $this->insertPasskey($this->userId, 'guid2', 'cred2', 'key2');

        $this->repository->delete($this->userId, 'cred1');

        $remaining = $this->repository->getList($this->userId);
        $this->assertCount(1, $remaining);
        $remainingPasskey = $remaining[0];
        $this->assertNotNull($remainingPasskey);
        $this->assertSame('cred2', $remainingPasskey->credential_id);
    }

    public function test_delete_does_not_affect_other_users(): void
    {
        /** @var User $user2 */
        $user2 = User::factory()->create();
        $this->insertPasskey($this->userId, 'guid1', 'shared_cred', 'key1');
        $this->insertPasskey($user2->id, 'guid2', 'shared_cred', 'key2');

        $this->repository->delete($this->userId, 'shared_cred');

        $this->assertSame(0, DB::table('user_passkeys')->where('user_id', $this->userId)->count());
        $this->assertSame(1, DB::table('user_passkeys')->where('user_id', $user2->id)->count());
    }

    public function test_get_list_returns_passkey_with_formatted_aaguid(): void
    {
        $this->insertPasskey($this->userId, 'aabbccdd11223344eeff556677889900', 'cred1', 'key1');

        $result = $this->repository->getList($this->userId);

        $this->assertCount(1, $result);
        $firstPasskey = $result[0];
        $this->assertNotNull($firstPasskey);
        $this->assertSame('aabbccdd-1122-3344-eeff-556677889900', $firstPasskey->getAaguidFormatted());
    }

    public function test_get_aaguids_returns_decoded_map(): void
    {
        Cache::forget('aaguids');
        Http::fake([
            'raw.githubusercontent.com/*' => Http::response(['aaguid-1' => ['name' => 'Test Key']]),
        ]);

        $this->assertSame(['aaguid-1' => ['name' => 'Test Key']], $this->repository->getAaguids());
    }

    public function test_get_aaguids_returns_false_on_http_failure(): void
    {
        Cache::forget('aaguids');
        Http::fake([
            'raw.githubusercontent.com/*' => Http::response('upstream error', 502),
        ]);

        $this->assertFalse($this->repository->getAaguids());
    }

    public function test_insert_user_passkey_persists_row_with_aaguid(): void
    {
        $this->repository->insertUserPasskey($this->userId, 'aabbccdd11223344', 'credhex01', 'pubkey01', 0);

        $row = DB::table('user_passkeys')->where('user_id', $this->userId)->first();

        $this->assertNotNull($row);
        // The migration renamed the column AAGUID -> aaguid; the insert
        // must use the lowercase key or strict mass-assignment discards
        // it (exception in non-production, silent NULL in production).
        $this->assertSame('aabbccdd11223344', $row->aaguid);
        $this->assertSame('credhex01', $row->credential_id);
    }

    private function insertPasskey(int $userId, string $aaguid, string $credentialId, string $publicKey): void
    {
        DB::table('user_passkeys')->insert([
            'user_id' => $userId,
            'AAGUID' => $aaguid,
            'credential_id' => $credentialId,
            'public_key' => $publicKey,
            'counter' => 0,
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);
    }
}
