<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Donations the contribution scan counted as voluntary while Mining Manager
 * is installed. Mining Manager matches payments only every few hours and a
 * director can assign one by hand later, so the hourly scan usually reads a
 * tax payment before Mining Manager has taken it. Each row waits here until
 * Mining Manager takes it, which moves its amount to tax payments, or until
 * it is 30 days old.
 */
class CreateCorpwalletmanagerDonationRechecks extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('corpwalletmanager_donation_rechecks')) {
            return;
        }

        Schema::create('corpwalletmanager_donation_rechecks', function (Blueprint $table) {
            $table->bigIncrements('id');

            // corporation_wallet_journals.id, the reference Mining Manager
            // records a payment under.
            $table->unsignedBigInteger('journal_id');
            $table->bigInteger('corporation_id');
            $table->bigInteger('character_id');
            $table->string('period', 7);
            $table->decimal('amount', 20, 2);
            $table->dateTime('journal_date');
            $table->timestamp('created_at')->nullable();

            $table->unique('journal_id', 'cwm_donation_rechecks_journal');
            $table->index('journal_date', 'cwm_donation_rechecks_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corpwalletmanager_donation_rechecks');
    }
}
