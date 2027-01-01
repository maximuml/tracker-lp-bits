<?php

declare(strict_types=1);

namespace Tests\Integration\Repositories;

use App\Repositories\CustomFieldRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Covers deleteValuesForTorrent(): removes exactly the rows of the given
 * torrent and reports the affected row count.
 */
#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class CustomFieldRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    private CustomFieldRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new CustomFieldRepository;
    }

    public function test_delete_values_for_torrent_removes_only_own_rows(): void
    {
        $now = date('Y-m-d H:i:s');
        DB::table('torrents_custom_field_values')->insert([
            ['torrent_id' => 900001, 'custom_field_id' => 1, 'custom_field_value' => 'a', 'created_at' => $now, 'updated_at' => $now],
            ['torrent_id' => 900001, 'custom_field_id' => 2, 'custom_field_value' => 'b', 'created_at' => $now, 'updated_at' => $now],
            ['torrent_id' => 900002, 'custom_field_id' => 1, 'custom_field_value' => 'c', 'created_at' => $now, 'updated_at' => $now],
        ]);

        $deleted = $this->repository->deleteValuesForTorrent(900001);

        $this->assertSame(2, $deleted);
        $this->assertSame(0, DB::table('torrents_custom_field_values')->where('torrent_id', 900001)->count());
        $this->assertSame(1, DB::table('torrents_custom_field_values')->where('torrent_id', 900002)->count());
    }

    public function test_delete_values_for_torrent_returns_zero_when_nothing_matches(): void
    {
        $this->assertSame(0, $this->repository->deleteValuesForTorrent(900099));
    }
}
