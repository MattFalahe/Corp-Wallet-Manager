<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daily goals get a category of their own in the contribution cache. The
 * corporation is paid each time a member completes one of CCP's daily goals,
 * which is neither ratting nor missions: under either, it would be taxed at
 * that category's alliance rate.
 *
 * Months already counted keep 0: only payouts that come in after the update
 * are counted.
 */
class AddDailyGoalsToCorpwalletmanagerContributions extends Migration
{
    private const TABLE = 'corpwalletmanager_character_contributions';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            if (! Schema::hasColumn(self::TABLE, 'daily_goal_amount')) {
                $table->decimal('daily_goal_amount', 20, 2)->default(0)->after('industry_count');
            }
            if (! Schema::hasColumn(self::TABLE, 'daily_goal_count')) {
                $table->unsignedInteger('daily_goal_count')->default(0)->after('daily_goal_amount');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (['daily_goal_count', 'daily_goal_amount'] as $column) {
            if (Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
}
