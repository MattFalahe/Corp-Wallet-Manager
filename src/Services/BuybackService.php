<?php

namespace CorpWalletManager\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Buyback Manager's contracts, read from its own tables the way Mining
 * Manager's are, so this works with Buyback Manager alone and without
 * Manager Core.
 *
 * Who paid a contract comes from the wallet journals, not from whom it was
 * made out to: a member can accept a contract made out to the corporation and
 * pay from their own wallet. The seller is the second party on every row a
 * contract's price moves in, which is what the character journal is indexed
 * by.
 */
class BuybackService
{
    private const CONTRACTS = 'buyback_manager_contracts';
    private const APPRAISALS = 'buyback_manager_appraisals';
    private const SETTINGS = 'buyback_manager_settings';

    /** The states Buyback Manager counts as completed. */
    private const COMPLETED = ['finished', 'finished_issuer', 'finished_contractor'];

    private const OPEN = ['outstanding', 'in_progress'];

    /** The rows a contract's price moves in: a character's, and a corporation's when it pays. */
    public const PRICE_REF_TYPES = ['contract_price', 'contract_price_payment_corp'];

    private const LIST_LIMIT = 25;

    private ?bool $available = null;

    /** @var array<int, array|null> by contract id */
    private array $contractCache = [];

    public function isAvailable(): bool
    {
        if ($this->available === null) {
            try {
                $this->available = class_exists(\BuybackManager\BuybackManagerServiceProvider::class)
                    && Schema::hasTable(self::CONTRACTS);
            } catch (\Throwable $e) {
                $this->available = false;
            }
        }

        return $this->available;
    }

    /** The start of the month $months - 1 back, so 1 is this month so far. */
    public static function windowStart(int $months): Carbon
    {
        return Carbon::now()->startOfMonth()->subMonthsNoOverflow(max(1, $months) - 1);
    }

    /**
     * Whether the corporation has anything to do with Buyback Manager: a
     * programme of its own, or contracts made out to it.
     */
    public function involves(int $corporationId): bool
    {
        if (! $this->isAvailable() || $corporationId <= 0) {
            return false;
        }

        if (Schema::hasTable(self::SETTINGS)
            && DB::table(self::SETTINGS)->where('corporation_id', $corporationId)->exists()) {
            return true;
        }

        return $this->scoped($corporationId)->exists();
    }

    /**
     * The director's Buyback tab: what the corporation's buyback bought over
     * the window, who paid for it, who sold, and what is still open.
     */
    public function corporationSummary(int $corporationId, int $months): array
    {
        $from = self::windowStart($months);

        $completed = $this->withMarketValue(
            $this->scoped($corporationId)
                ->whereIn('c.status', self::COMPLETED)
                ->where('c.completed_date', '>=', $from)
                ->select(['c.contract_id', 'c.corporation_id', 'c.issuer_id', 'c.target_corporation_id', 'c.asked_price', 'c.completed_date'])
        )->get();

        $payers = $this->payers($completed);

        $totals = [
            'contracts' => 0, 'paid' => 0.0, 'paid_wallet' => 0.0, 'paid_characters' => 0.0,
            'paid_other_corporations' => 0.0, 'unseen' => 0.0, 'unseen_contracts' => 0,
            'market_value' => 0.0, 'paid_appraised' => 0.0,
        ];
        $monthly = [];
        $sellers = [];
        $paidBy = [];

        foreach ($completed as $c) {
            $paid = (float) ($c->asked_price ?? 0);
            $market = (float) ($c->market_value ?? 0);
            $month = substr((string) $c->completed_date, 0, 7);
            $seller = (int) $c->issuer_id;
            $payer = $payers[(int) $c->contract_id] ?? null;

            $totals['contracts']++;
            $totals['paid'] += $paid;
            if ($market > 0) {
                $totals['market_value'] += $market;
                $totals['paid_appraised'] += $paid;
            }

            $monthly[$month] ??= ['month' => $month, 'contracts' => 0, 'sellers' => [], 'paid' => 0.0, 'paid_wallet' => 0.0, 'market_value' => 0.0];
            $monthly[$month]['contracts']++;
            $monthly[$month]['sellers'][$seller] = true;
            $monthly[$month]['paid'] += $paid;
            $monthly[$month]['market_value'] += $market;

            $sellers[$seller] ??= ['id' => $seller, 'contracts' => 0, 'paid' => 0.0, 'market_value' => 0.0, 'paid_appraised' => 0.0];
            $sellers[$seller]['contracts']++;
            $sellers[$seller]['paid'] += $paid;
            if ($market > 0) {
                $sellers[$seller]['market_value'] += $market;
                $sellers[$seller]['paid_appraised'] += $paid;
            }

            if ($payer === null) {
                $totals['unseen'] += $paid;
                $totals['unseen_contracts']++;
            } elseif ($payer['type'] === 'corporation' && $payer['id'] === $corporationId) {
                $totals['paid_wallet'] += $paid;
                $monthly[$month]['paid_wallet'] += $paid;
            } else {
                $totals[$payer['type'] === 'corporation' ? 'paid_other_corporations' : 'paid_characters'] += $paid;
                $key = $payer['type'] . ':' . $payer['id'];
                $paidBy[$key] ??= ['id' => $payer['id'], 'type' => $payer['type'], 'contracts' => 0, 'paid' => 0.0];
                $paidBy[$key]['contracts']++;
                $paidBy[$key]['paid'] += $paid;
            }
        }

        $open = $this->withMarketValue(
            $this->openContracts($this->scoped($corporationId))
                ->select(['c.contract_id', 'c.issuer_id', 'c.asked_price', 'c.total_value', 'c.items_count', 'c.issued_date', 'c.expires_at', 'c.flags_json'])
        )->orderByDesc('c.issued_date')->get();

        $sellers = collect($sellers)->sortByDesc('paid')->take(self::LIST_LIMIT)->values()->all();
        $paidBy = collect($paidBy)->sortByDesc('paid')->take(self::LIST_LIMIT)->values()->all();
        $openList = $open->take(self::LIST_LIMIT);

        $names = $this->names(array_merge(
            array_column($sellers, 'id'),
            array_column($paidBy, 'id'),
            $openList->pluck('issuer_id')->all()
        ));

        ksort($monthly);

        return [
            'months' => $months,
            'from' => $from->toDateString(),
            'programme' => $this->programme($corporationId),
            'totals' => [
                'contracts' => $totals['contracts'],
                'sellers' => count(array_unique($completed->pluck('issuer_id')->map(fn ($id) => (int) $id)->all())),
                'paid' => round($totals['paid'], 2),
                'paid_wallet' => round($totals['paid_wallet'], 2),
                'paid_characters' => round($totals['paid_characters'], 2),
                'paid_other_corporations' => round($totals['paid_other_corporations'], 2),
                'unseen' => round($totals['unseen'], 2),
                'unseen_contracts' => $totals['unseen_contracts'],
                'market_value' => round($totals['market_value'], 2),
                'rate' => self::rate($totals['paid_appraised'], $totals['market_value']),
            ],
            'monthly' => array_values(array_map(fn (array $m) => [
                'month' => $m['month'],
                'contracts' => $m['contracts'],
                'sellers' => count($m['sellers']),
                'paid' => round($m['paid'], 2),
                'paid_wallet' => round($m['paid_wallet'], 2),
                'market_value' => round($m['market_value'], 2),
            ], $monthly)),
            'sellers' => array_map(fn (array $s) => [
                'id' => $s['id'],
                'name' => $names[$s['id']] ?? ('Character ' . $s['id']),
                'contracts' => $s['contracts'],
                'paid' => round($s['paid'], 2),
                'market_value' => round($s['market_value'], 2),
                'rate' => self::rate($s['paid_appraised'], $s['market_value']),
            ], $sellers),
            'paid_by' => array_map(fn (array $p) => [
                'id' => $p['id'],
                'type' => $p['type'],
                'name' => $names[$p['id']] ?? (ucfirst($p['type']) . ' ' . $p['id']),
                'contracts' => $p['contracts'],
                'paid' => round($p['paid'], 2),
            ], $paidBy),
            'open' => [
                'count' => $open->count(),
                'asked' => round((float) $open->sum('asked_price'), 2),
                'contracts' => $openList->map(fn ($c) => [
                    'contract_id' => (int) $c->contract_id,
                    'seller' => $names[(int) $c->issuer_id] ?? ('Character ' . $c->issuer_id),
                    'asked' => (float) ($c->asked_price ?? 0),
                    'quoted' => (float) $c->total_value,
                    'market_value' => (float) ($c->market_value ?? 0),
                    'items' => (int) $c->items_count,
                    'issued' => $c->issued_date ? substr((string) $c->issued_date, 0, 16) : null,
                    'expires' => $c->expires_at ? substr((string) $c->expires_at, 0, 16) : null,
                    'flagged' => ! empty(json_decode((string) ($c->flags_json ?? ''), true)),
                ])->values()->all(),
            ],
        ];
    }

    /**
     * The member page's My Buyback card: what the viewer's characters sold to
     * this corporation's buyback over the window, and what is still open.
     *
     * @param int[] $characterIds
     */
    public function memberSummary(array $characterIds, int $corporationId, int $months): array
    {
        $characterIds = array_values(array_filter(array_map('intval', $characterIds)));
        $from = self::windowStart($months);

        $completed = $this->withMarketValue(
            $this->scoped($corporationId)
                ->whereIn('c.issuer_id', $characterIds)
                ->whereIn('c.status', self::COMPLETED)
                ->where('c.completed_date', '>=', $from)
                ->select(['c.issuer_id', 'c.asked_price', 'c.completed_date'])
        )->get();

        $open = $this->openContracts($this->scoped($corporationId)->whereIn('c.issuer_id', $characterIds))
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(c.asked_price), 0) AS asked')
            ->first();

        $market = 0.0;
        $paidAppraised = 0.0;
        foreach ($completed as $c) {
            if ((float) ($c->market_value ?? 0) > 0) {
                $market += (float) $c->market_value;
                $paidAppraised += (float) ($c->asked_price ?? 0);
            }
        }

        return [
            'months' => $months,
            'from' => $from->toDateString(),
            'received' => round((float) $completed->sum('asked_price'), 2),
            'contracts' => $completed->count(),
            'characters' => $completed->pluck('issuer_id')->unique()->count(),
            'market_value' => round($market, 2),
            'rate' => self::rate($paidAppraised, $market),
            'last_sale' => $completed->max('completed_date') ? substr((string) $completed->max('completed_date'), 0, 16) : null,
            'open_count' => (int) ($open->n ?? 0),
            'open_asked' => round((float) ($open->asked ?? 0), 2),
        ];
    }

    /**
     * The Buyback Manager contract a journal row paid or received, for the
     * alerts and Wallet Trace, or null when it is not one.
     */
    public function contractForJournalRow($row): ?array
    {
        if (! $this->isAvailable()
            || ($row->context_id_type ?? null) !== 'contract_id'
            || ! in_array($row->ref_type ?? null, self::PRICE_REF_TYPES, true)) {
            return null;
        }

        $contractId = (int) ($row->context_id ?? 0);
        if ($contractId <= 0) {
            return null;
        }

        if (! array_key_exists($contractId, $this->contractCache)) {
            $c = $this->withMarketValue(
                DB::table(self::CONTRACTS . ' as c')
                    ->where('c.contract_id', $contractId)
                    ->select(['c.contract_id', 'c.corporation_id', 'c.issuer_id', 'c.status', 'c.target_type', 'c.asked_price', 'c.total_value', 'c.items_count'])
            )->first();

            $this->contractCache[$contractId] = $c === null ? null : [
                'contract_id' => (int) $c->contract_id,
                'programme_corporation_id' => (int) $c->corporation_id,
                'seller_id' => (int) $c->issuer_id,
                'status' => (string) $c->status,
                'target_type' => $c->target_type !== null ? (string) $c->target_type : null,
                'asked' => (float) ($c->asked_price ?? 0),
                'quoted' => (float) $c->total_value,
                'market_value' => $c->market_value !== null ? (float) $c->market_value : null,
                'items' => (int) $c->items_count,
            ];
        }

        return $this->contractCache[$contractId];
    }

    /**
     * A character's journal rows in the window that paid for or were paid
     * by a Buyback Manager contract, by journal id.
     *
     * @return array<int, array{kind: string, ref_type: string, amount: float}>
     */
    public function characterRows(int $characterId, Carbon $from, Carbon $to): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        $rows = DB::table('character_wallet_journals as j')
            ->join(self::CONTRACTS . ' as c', 'c.contract_id', '=', 'j.context_id')
            ->where('j.character_id', $characterId)
            ->whereBetween('j.date', [$from, $to])
            ->whereIn('j.ref_type', self::PRICE_REF_TYPES)
            ->where('j.context_id_type', 'contract_id')
            ->get(['j.id', 'j.ref_type', 'j.amount']);

        $found = [];
        foreach ($rows as $r) {
            $amount = (float) $r->amount;
            if ($amount == 0.0) {
                continue;
            }
            $found[(int) $r->id] = [
                'kind' => $amount > 0 ? 'sale' : 'purchase',
                'ref_type' => (string) $r->ref_type,
                'amount' => abs($amount),
            ];
        }

        return $found;
    }

    /** Contracts of the corporation's programme, and contracts made out to it from another's. */
    private function scoped(int $corporationId)
    {
        return DB::table(self::CONTRACTS . ' as c')
            ->where(function ($q) use ($corporationId) {
                $q->where('c.corporation_id', $corporationId)
                    ->orWhere('c.target_corporation_id', $corporationId);
            });
    }

    /** Still open: an expired contract stays outstanding in SeAT for good. */
    private function openContracts($query)
    {
        return $query->whereIn('c.status', self::OPEN)
            ->whereNull('c.expired_at')
            ->where(function ($q) {
                $q->whereNull('c.expires_at')->orWhere('c.expires_at', '>', Carbon::now());
            });
    }

    private function withMarketValue($query)
    {
        if (Schema::hasTable(self::APPRAISALS)) {
            return $query->leftJoin(self::APPRAISALS . ' as a', 'a.id', '=', 'c.appraisal_id')
                ->addSelect(DB::raw('a.total_market_value AS market_value'));
        }

        return $query->addSelect(DB::raw('NULL AS market_value'));
    }

    /**
     * Who paid each completed contract, from the journals SeAT holds: the
     * corporation wallet that paid, or the character who accepted it and
     * paid from their own. A contract in neither is left out.
     *
     * @return array<int, array{type: string, id: int}> by contract id
     */
    private function payers($contracts): array
    {
        if ($contracts->isEmpty()) {
            return [];
        }

        $payers = [];
        $dates = $contracts->pluck('completed_date')->filter();
        $from = Carbon::parse($dates->min())->subDay();
        $to = Carbon::parse($dates->max())->addDay();

        $corporations = $contracts->flatMap(fn ($c) => [(int) $c->corporation_id, (int) ($c->target_corporation_id ?? 0)])
            ->filter()->unique()->values()->all();

        foreach ($contracts->pluck('contract_id')->map(fn ($id) => (int) $id)->values()->chunk(500) as $chunk) {
            $rows = DB::table('corporation_wallet_journals')
                ->whereIn('corporation_id', $corporations)
                ->whereBetween('date', [$from, $to])
                ->where('ref_type', 'contract_price_payment_corp')
                ->where('context_id_type', 'contract_id')
                ->whereIn('context_id', $chunk->values()->all())
                ->where('amount', '<', 0)
                ->get(['context_id', 'corporation_id']);
            foreach ($rows as $r) {
                $payers[(int) $r->context_id] = ['type' => 'corporation', 'id' => (int) $r->corporation_id];
            }
        }

        $left = $contracts->reject(fn ($c) => isset($payers[(int) $c->contract_id]));
        if ($left->isNotEmpty()) {
            $sellers = $left->pluck('issuer_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            foreach ($left->pluck('contract_id')->map(fn ($id) => (int) $id)->values()->chunk(500) as $chunk) {
                $rows = DB::table('character_wallet_journals')
                    ->where('ref_type', 'contract_price')
                    ->whereIn('second_party_id', $sellers)
                    ->where('context_id_type', 'contract_id')
                    ->whereIn('context_id', $chunk->values()->all())
                    ->where('amount', '<', 0)
                    ->get(['context_id', 'character_id']);
                foreach ($rows as $r) {
                    $payers[(int) $r->context_id] ??= ['type' => 'character', 'id' => (int) $r->character_id];
                }
            }
        }

        return $payers;
    }

    /** The corporation's own programme, or null when it runs none. */
    private function programme(int $corporationId): ?array
    {
        if (! Schema::hasTable(self::SETTINGS)) {
            return null;
        }

        $setting = DB::table(self::SETTINGS)
            ->where('corporation_id', $corporationId)
            ->first(['enabled', 'target_type']);

        return $setting === null ? null : [
            'enabled' => (bool) $setting->enabled,
            'target_type' => (string) ($setting->target_type ?: 'my_corp'),
        ];
    }

    /** @return array<int, string> */
    private function names(array $ids): array
    {
        try {
            // An id no table knows comes back as "Unknown"; the caller's
            // "Character 123" says more than that.
            $resolved = array_filter(
                app(EntityNameResolver::class)->resolve($ids, false),
                fn (array $r) => ($r['source'] ?? '') !== ''
            );

            return array_map(fn (array $r) => $r['name'], $resolved);
        } catch (\Throwable $e) {
            Log::warning('BuybackService: names not resolved', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /** What was paid as a percentage of market value, or null with nothing appraised. */
    private static function rate(float $paid, float $market): ?float
    {
        return $market > 0 ? round($paid / $market * 100, 1) : null;
    }
}
