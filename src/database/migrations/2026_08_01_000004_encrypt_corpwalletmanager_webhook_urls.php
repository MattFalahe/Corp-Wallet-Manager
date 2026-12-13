<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encrypts the webhook URLs already saved, as the Webhook model now reads and
 * writes them. The column is TEXT already, so the longer encrypted form fits.
 * Only rows still in plain text are touched, so this can run on an install
 * that is part way through.
 *
 * Code older than this reads the encrypted text as a broken URL and sends
 * nothing, so going back takes the down() below as well as the old code.
 */
class EncryptCorpwalletmanagerWebhookUrls extends Migration
{
    private const TABLE = 'corpwalletmanager_webhooks';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'webhook_url')) {
            return;
        }

        foreach (DB::table(self::TABLE)->get(['id', 'webhook_url']) as $row) {
            if (preg_match('#^https?://#i', (string) $row->webhook_url)) {
                DB::table(self::TABLE)->where('id', $row->id)->update(['webhook_url' => Crypt::encryptString($row->webhook_url)]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'webhook_url')) {
            return;
        }

        foreach (DB::table(self::TABLE)->get(['id', 'webhook_url']) as $row) {
            $value = (string) $row->webhook_url;
            if ($value === '' || preg_match('#^https?://#i', $value)) {
                continue;
            }

            try {
                DB::table(self::TABLE)->where('id', $row->id)->update(['webhook_url' => Crypt::decryptString($value)]);
            } catch (DecryptException $e) {
                // Made with another APP_KEY, so nothing here can read it. It is
                // left as it is in case that key comes back; the old code's URL
                // check in Diagnostics flags it meanwhile.
            }
        }
    }
}
