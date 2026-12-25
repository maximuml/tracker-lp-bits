<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A user-wide secret has no torrent. It was stored as torrent_id = 0, which
 * the foreign key to torrents rejects, so NULL now marks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('torrent_secrets', function (Blueprint $table) {
            $table->unsignedMediumInteger('torrent_id')->nullable()->default(null)->change();
        });
        DB::table('torrent_secrets')->where('torrent_id', 0)->update(['torrent_id' => null]);
    }

    public function down(): void
    {
        DB::table('torrent_secrets')->whereNull('torrent_id')->delete();
        Schema::table('torrent_secrets', function (Blueprint $table) {
            $table->unsignedMediumInteger('torrent_id')->default(0)->change();
        });
    }
};
