<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * users.email carried only a non-unique index, so two accounts could share
 * an address when registration/invite/email-change checks raced or a write
 * path skipped the application-level check. Unlike the readposts migration
 * duplicates here cannot be auto-merged — each row is a real account — so
 * the migration refuses to run while duplicates exist and reports them for
 * manual resolution.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('users')
            ->select(DB::raw('LOWER(email) as email_lower'), DB::raw('COUNT(*) as c'), DB::raw('GROUP_CONCAT(id ORDER BY id) as ids'))
            ->groupBy('email_lower')
            ->having('c', '>', 1)
            ->get();

        if ($duplicates->isNotEmpty()) {
            $report = $duplicates
                ->map(fn ($dupe) => sprintf('%s x%d (user ids: %s)', $dupe->email_lower, $dupe->c, $dupe->ids))
                ->implode('; ');
            throw new RuntimeException(
                'Cannot add unique index on users.email: duplicate emails exist. '
                .'Resolve them manually (merge or change addresses), then re-run the migration. Duplicates: '.$report
            );
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex('users_email_index');
            $table->unique('email', 'users_email_unique');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique('users_email_unique');
            $table->index('email', 'users_email_index');
        });
    }
};
