<?php

namespace CorpWalletManager\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use CorpWalletManager\Services\ContributionService;

/**
 * Hourly per-character contribution cache updater.
 *
 * Incremental scan of corporation_wallet_journals by the monotonic
 * internal_id surrogate, classifying each new row into a per-character
 * bucket and atomically incrementing the cache row in
 * corpwalletmanager_character_contributions.
 *
 * First run silently adopts the current high-water mark so enabling this
 * never replays journal history. Operators wanting historical leaderboards
 * run `corpwalletmanager:backfill-contributions --months=N` once after
 * upgrading.
 */
class ComputeCharacterContributions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var int */
    public $timeout = 300;

    /** @var int */
    public $tries = 1;

    /** Unused while $tries is 1; there so raising it never retries straight away. */
    public $backoff = [60];

    /** Max journal rows handled per run; the rest roll forward to the next run. */
    private const BATCH_CAP = 10000;

    public function tags(): array
    {
        return ['corpwalletmanager', 'contributions'];
    }

    public function handle(): void
    {
        // corpwalletmanager:recount-mining-tax holds this while it rewrites
        // past months; rows this run would read wait for the next one. A cache
        // store that cannot lock must not stop the scan, so that runs unlocked.
        $lock = null;
        try {
            $lock = Cache::lock(ContributionService::CACHE_LOCK, $this->timeout + 60);
            if (! $lock->get()) {
                Log::info('ComputeCharacterContributions: the contribution cache is being recounted, skipping this run');
                return;
            }
        } catch (\Throwable $e) {
            $lock = null;
        }

        try {
            $this->scan(app(ContributionService::class));
        } finally {
            $lock?->release();
        }
    }

    private function scan(ContributionService $service): void
    {
        if (! $service->cacheIsReady()) {
            Log::info('ComputeCharacterContributions: the migrations have not run yet, skipping this run');
            return;
        }

        $watermark = $service->getWatermark();

        // First run: adopt the current high-water mark and instruct the
        // operator to backfill if they want historical leaderboards.
        if ($watermark === null) {
            $max = (int) DB::table('corporation_wallet_journals')->max('internal_id');
            $service->setWatermark($max);
            Log::info('ComputeCharacterContributions: first run, watermark initialised', [
                'watermark' => $max,
                'note'      => 'Run `php artisan corpwalletmanager:backfill-contributions --months=N` to populate history.',
            ]);
            return;
        }

        // Before the scan, so quiet hours run it too: Mining Manager
        // matches payments on its own schedule, not when new rows arrive.
        $moved = $service->recheckDonations();
        if ($moved > 0) {
            Log::info('ComputeCharacterContributions: donations Mining Manager took as tax moved to tax payments', [
                'moved' => $moved,
            ]);
        }

        // Read before the rows, not after: SeAT keeps inserting journal rows
        // while this batch is classified, and a max() taken afterwards would
        // move the watermark past rows nobody read.
        $ceiling = (int) (DB::table('corporation_wallet_journals')->max('internal_id') ?? 0);
        if ($ceiling <= $watermark) {
            return;
        }

        $rows = DB::table('corporation_wallet_journals')
            ->where('internal_id', '>', $watermark)
            ->where('internal_id', '<=', $ceiling)
            ->orderBy('internal_id')
            ->limit(self::BATCH_CAP + 1)
            ->get();

        $capped = $rows->count() > self::BATCH_CAP;
        $rows = $rows->take(self::BATCH_CAP);

        if ($rows->isEmpty()) {
            return;
        }

        $processed = $service->applyJournalBatch($rows);

        // Capped: resume right after the last row handled. Otherwise every
        // row up to the ceiling was read.
        $newWatermark = $capped ? (int) $rows->last()->internal_id : $ceiling;

        $service->setWatermark($newWatermark);

        Log::info('ComputeCharacterContributions: batch processed', [
            'scanned'       => $rows->count(),
            'classified'    => $processed,
            'capped'        => $capped,
            'new_watermark' => $newWatermark,
        ]);

        // After the cache is up to date, evaluate the three HR-Manager-
        // facing member.* edge-transition events (stall / lifetime
        // milestone / tax compliance drop) and publish on transitions.
        // Skipped on capped runs because the cache may not reflect a
        // complete picture for the trailing months yet; next un-capped
        // run picks it up. Notifier itself is class_exists-guarded for
        // standalone CWM so this is cheap even without MC installed.
        if (! $capped) {
            try {
                $summary = app(\CorpWalletManager\Services\MemberMilestoneNotifier::class)->runSweep();
                if (array_sum(array_intersect_key($summary, ['stalled'=>1,'milestone'=>1,'compliance_dropped'=>1])) > 0) {
                    Log::info('ComputeCharacterContributions: milestone sweep published events', $summary);
                }
            } catch (\Throwable $e) {
                // Don't let event-publish failures abort the contribution
                // pipeline - the cache update is the primary contract.
                Log::warning('ComputeCharacterContributions: milestone sweep failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
