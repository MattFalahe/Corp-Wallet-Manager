<?php

namespace CorpWalletManager\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use CorpWalletManager\Models\CharacterContribution;
use CorpWalletManager\Models\Settings;
use CorpWalletManager\Services\ContributionService;

/**
 * For an operator who wants months counted before 3.0.3 to split Mining
 * Manager tax payments from voluntary donations the way 3.0.3 does. Nothing
 * runs it on its own and an update never changes months already counted, so
 * it only shows what would change unless --apply is given.
 */
class RecountMiningTaxCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'corpwalletmanager:recount-mining-tax
                            {--months=12 : How many trailing months (including current) to recount}
                            {--apply : Write the recount; without it nothing changes}';

    /**
     * @var string
     */
    protected $description = 'Optional: count past donations again, moving Mining Manager tax payments counted as voluntary to Tax Payment';

    public function handle(): int
    {
        $service = app(ContributionService::class);

        if (! $service->isMmInstalled()) {
            $this->error('Mining Manager is not installed, so there is no tax to tell apart from donations.');
            return 1;
        }
        if ($service->getWatermark() === null) {
            $this->info('No contributions have been counted yet. Nothing to recount.');
            return 0;
        }

        $months = max(1, (int) $this->option('months'));
        $apply = (bool) $this->option('apply');

        $periods = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $periods[] = Carbon::now()->subMonthsNoOverflow($i)->format('Y-m');
        }

        $corporations = CharacterContribution::whereIn('period', $periods)
            ->distinct()
            ->orderBy('corporation_id')
            ->pluck('corporation_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if (empty($corporations)) {
            $this->info('No contributions were counted in ' . $periods[0] . ' to ' . end($periods) . '. Nothing to recount.');
            return 0;
        }

        if ($apply && $this->input->isInteractive() && ! $this->confirm(
            'Recount donations from ' . $periods[0] . ' to ' . end($periods) . '? Corp Wallet Manager keeps no copy of the split it replaces.',
            false
        )) {
            $this->info('Nothing changed.');
            return 0;
        }

        // The hourly scan writes the same rows; it waits for this, and this
        // waits for a scan already running.
        $lock = Cache::lock(ContributionService::CACHE_LOCK, 3600);
        try {
            $lock->block(360);
        } catch (LockTimeoutException $e) {
            $this->error('The hourly contributions run has not finished. Try again in a few minutes.');
            return 1;
        }

        $names = DB::table('corporation_infos')->whereIn('corporation_id', $corporations)->pluck('name', 'corporation_id');
        $table = [];
        $toTax = [0.0, 0];
        $toVoluntary = [0.0, 0];
        $members = [];
        $leftAlone = [];

        try {
            if ($apply) {
                $service->markTaxRecountedFrom($periods[0]);
            }

            foreach ($corporations as $corporationId) {
                foreach ($periods as $period) {
                    $result = $service->recountMiningTax($corporationId, $period, $apply);
                    $corporation = $names[$corporationId] ?? (string) $corporationId;

                    if ($result['mismatched'] > 0) {
                        $leftAlone[] = "{$corporation} {$period}";
                        continue;
                    }
                    if (empty($result['changes'])) {
                        continue;
                    }

                    $taxBefore = $taxAfter = $volBefore = $volAfter = 0.0;
                    foreach ($result['changes'] as $characterId => $change) {
                        [$tb, $tnb, $vb] = $change['before'];
                        [$ta, $tna, $va] = $change['after'];
                        $taxBefore += $tb;
                        $taxAfter += $ta;
                        $volBefore += $vb;
                        $volAfter += $va;
                        if ($ta > $tb) {
                            $toTax[0] += $ta - $tb;
                            $toTax[1] += $tna - $tnb;
                        } elseif ($ta < $tb) {
                            $toVoluntary[0] += $tb - $ta;
                            $toVoluntary[1] += $tnb - $tna;
                        }
                        $members["{$corporationId}|{$characterId}"] = true;
                    }

                    $table[] = [
                        $corporation,
                        $period,
                        count($result['changes']),
                        $this->isk($taxBefore) . ' -> ' . $this->isk($taxAfter),
                        $this->isk($volBefore) . ' -> ' . $this->isk($volAfter),
                    ];
                }
            }
        } finally {
            $lock->release();
        }

        if (empty($table)) {
            $this->info('Every donation from ' . $periods[0] . ' to ' . end($periods) . ' is already counted the current way.');
        } else {
            $this->table(['Corporation', 'Month', 'Members', 'Tax Payment', 'Voluntary Donation'], $table);
            $this->line(sprintf(
                '%s in %d donations %s from Voluntary Donation to Tax Payment, across %d members.',
                $this->isk($toTax[0]),
                $toTax[1],
                $apply ? 'moved' : 'would move',
                count($members)
            ));
            if ($toVoluntary[1] > 0) {
                // The recount follows Mining Manager as it stands, so a payment it
                // counted as tax when the month was read and no longer does goes back.
                $this->line(sprintf(
                    '%s in %d donations %s back to Voluntary Donation: Mining Manager no longer counts them as tax.',
                    $this->isk($toVoluntary[0]),
                    $toVoluntary[1],
                    $apply ? 'moved' : 'would move'
                ));
            }
            $this->line('Each member keeps the same total; only the split between the two changes.');
            if (Settings::getFloatSetting('alliance_tax_tax_payment_pct', 0.0) != Settings::getFloatSetting('alliance_tax_donation_voluntary_pct', 0.0)) {
                $this->warn('Tax Payment and Voluntary Donation carry different alliance tax rates, so Alliance Tax\'s expected figures for these months change too.');
            }
        }

        if (! empty($leftAlone)) {
            $this->warn('Left as they are, because a member\'s donations counted there do not match the journal (a month counted only in part, such as the one Corp Wallet Manager was installed in): ' . implode(', ', $leftAlone));
        }

        if (! $apply && ! empty($table)) {
            $this->info('Nothing changed. Run again with --apply to write this.');
        }

        return 0;
    }

    private function isk(float $amount): string
    {
        return number_format($amount / 1_000_000, 2) . 'M';
    }
}
