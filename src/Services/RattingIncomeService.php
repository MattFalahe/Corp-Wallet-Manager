<?php

namespace CorpWalletManager\Services;

use CorpWalletManager\Support\JournalFilters;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates per-character ratting income from SeAT's
 * corporation_wallet_journals table, which holds the corporation's cut: its
 * share of each bounty, ESS payout and mission reward. Read live, so every
 * month counts, including the ones the contribution cache counted before 3.0.3
 * without most of their ratting.
 *
 * Consumed by the Manager Core PluginBridge capabilities registered in
 * CorpWalletManagerServiceProvider when MC is installed, and available
 * for direct injection when callers prefer not to route through MC.
 *
 * CONTRACT NOTE: every method here is PER CHARACTER and must stay that
 * way. HR Manager does its own alt rollup, so making any method sum a
 * player's alts internally would multiply income by the alt count at the
 * consumer (3 alts -> 3x) and break the frozen cross-plugin contract. For a
 * player-level total, add a NEW method + a NEW capability (e.g.
 * getPlayerIncome via refresh_tokens.user_id) and update HR in lockstep. Do
 * not change these.
 */
class RattingIncomeService
{
    /** The types ContributionService counts as ratting and mission, each under what it was paid for. */
    private const STREAMS = [
        'bounty_prizes'                                    => 'bounty',
        'bounty_prize'                                     => 'bounty',
        'bounty_prize_corporation_tax'                     => 'bounty',
        'ess_escrow_transfer'                              => 'ess',
        'agent_mission_reward'                             => 'mission',
        'agent_mission_time_bonus_reward'                  => 'mission',
        'agent_mission_reward_corporation_tax'             => 'mission',
        'agent_mission_time_bonus_reward_corporation_tax'  => 'mission',
    ];

    private const CACHE_TTL_SECONDS = 60;

    public function getCharacterIncome(int $characterId, int $corporationId, int $months = 6): ?object
    {
        return Cache::remember(
            $this->cacheKey('income', $characterId, $corporationId, $months),
            self::CACHE_TTL_SECONDS,
            fn () => $this->baseQuery($characterId, $corporationId, $months)
                ->selectRaw('SUM(amount) as total_income, COUNT(*) as transaction_count, MIN(date) as first_activity, MAX(date) as last_activity')
                ->first()
        );
    }

    public function getCharacterMonthly(int $characterId, int $corporationId, int $months = 6)
    {
        return Cache::remember(
            $this->cacheKey('monthly', $characterId, $corporationId, $months),
            self::CACHE_TTL_SECONDS,
            fn () => $this->baseQuery($characterId, $corporationId, $months)
                ->selectRaw("DATE_FORMAT(date, '%Y-%m') as month, SUM(amount) as total_income, COUNT(*) as transaction_count")
                ->groupBy('month')
                ->orderBy('month', 'desc')
                ->get()
        );
    }

    public function getCharacterBreakdown(int $characterId, int $corporationId, int $months = 6)
    {
        return Cache::remember(
            $this->cacheKey('breakdown', $characterId, $corporationId, $months),
            self::CACHE_TTL_SECONDS,
            fn () => $this->baseQuery($characterId, $corporationId, $months)
                ->selectRaw('ref_type, SUM(amount) as total, COUNT(*) as count')
                ->groupBy('ref_type')
                ->get()
        );
    }

    /**
     * Every pilot's cut to the corporation by calendar month, the current one
     * included, with bounties, ESS and missions apart. One read for the whole
     * corporation: the journal has no index on the pilot, so asking a
     * character at a time reads the same rows again for each one. months=0 is
     * everything the journal holds, read in full.
     *
     * @return array{corporation_id: int, months: int, characters: array<int, array{last_activity: string, months: array<string, array{bounty: float, ess: float, mission: float}>}>}
     */
    public function getCorpMonthly(int $corporationId, int $months = 0): array
    {
        return Cache::remember(
            $this->cacheKey('corp-monthly', 0, $corporationId, $months),
            self::CACHE_TTL_SECONDS,
            function () use ($corporationId, $months) {
                $rows = DB::table('corporation_wallet_journals')
                    ->where('corporation_id', $corporationId)
                    ->where('second_party_id', '>=', 90_000_000)
                    ->where('second_party_id', '!=', $corporationId)
                    ->whereIn('ref_type', array_keys(self::STREAMS))
                    ->when($months > 0, fn ($q) => JournalFilters::datedFrom($q, now()->startOfMonth()->subMonthsNoOverflow($months - 1)))
                    ->groupBy('second_party_id', 'month', 'ref_type')
                    ->selectRaw("second_party_id, DATE_FORMAT(date, '%Y-%m') as month, ref_type, SUM(amount) as total, MAX(date) as last_activity")
                    ->orderBy('month')
                    ->get();

                $characters = [];
                foreach ($rows as $row) {
                    $id = (int) $row->second_party_id;
                    $characters[$id]['last_activity'] = max($characters[$id]['last_activity'] ?? '', (string) $row->last_activity);
                    $characters[$id]['months'][$row->month] ??= ['bounty' => 0.0, 'ess' => 0.0, 'mission' => 0.0];
                    $characters[$id]['months'][$row->month][self::STREAMS[$row->ref_type]] += (float) $row->total;
                }

                return ['corporation_id' => $corporationId, 'months' => $months, 'characters' => $characters];
            }
        );
    }

    private function baseQuery(int $characterId, int $corporationId, int $months)
    {
        $query = DB::table('corporation_wallet_journals')
            ->where('corporation_id', $corporationId)
            ->where('second_party_id', $characterId)
            ->whereIn('ref_type', array_keys(self::STREAMS));

        return JournalFilters::datedFrom($query, now()->subMonthsNoOverflow($months));
    }

    private function cacheKey(string $kind, int $characterId, int $corporationId, int $months): string
    {
        return sprintf('cwm:ratting:%s:%d:%d:%d', $kind, $corporationId, $characterId, $months);
    }
}
