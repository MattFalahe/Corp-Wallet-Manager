<?php

namespace CorpWalletManager\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ratting figures from Ratting Manager, read through Manager Core.
 *
 * Ratting Manager sees what the corporation journal cannot: each pilot's own
 * bounty and ESS, the hours behind them, and players who used to rat and have
 * stopped. It answers only for the corporations it tracks, and only once its
 * first import is done, so every method returns null when it cannot answer and
 * the caller shows what CWM has on its own.
 *
 * Ratting Manager's Help looks for this class to tell whether CWM reads its
 * figures, so keep the name.
 */
class RattingManagerService
{
    /** The corporation journal rows that carry the corporation's cut of ratting. */
    public const CUT_REF_TYPES = [
        'bounty' => ['bounty_prizes', 'bounty_prize'],
        'ess'    => ['ess_escrow_transfer'],
    ];

    /**
     * True when Manager Core is installed and Ratting Manager has registered
     * its capabilities. Says nothing about whether it tracks a corporation.
     */
    public function isAvailable(): bool
    {
        return $this->bridge('ratting.getCorpRatters') !== null;
    }

    /**
     * One player's ratting, as Ratting Manager's leaderboard has it: every
     * character on the same SeAT user, or null when it cannot answer for them.
     */
    public function playerSummary(int $characterId, ?int $corporationId, int $months = 6): ?array
    {
        $bridge = $this->bridge('ratting.getPlayerSummary');
        if ($bridge === null) {
            return null;
        }

        $answer = $this->answer(fn () => $bridge->call('ratting-manager', 'ratting.getPlayerSummary', $characterId, $corporationId, $months));
        if ($answer === null || empty($answer['covered'])) {
            return null;
        }

        return $answer;
    }

    /**
     * Everyone who ratted for the corporation in the window, with the window
     * and the time of Ratting Manager's last import, or null when it does not
     * track the corporation.
     */
    public function corpRatters(int $corporationId, int $months = 6): ?array
    {
        $bridge = $this->bridge('ratting.getCorpRatters');
        if ($bridge === null) {
            return null;
        }

        $answer = $this->answer(fn () => $bridge->call('ratting-manager', 'ratting.getCorpRatters', $corporationId, $months));
        if ($answer === null || empty($answer['tracked'])) {
            return null;
        }

        return $answer;
    }

    /**
     * Ratting Manager's Gone quiet list for the corporation, or null when it
     * does not track it.
     */
    public function corpGoneQuiet(int $corporationId): ?array
    {
        $bridge = $this->bridge('ratting.getCorpGoneQuiet');
        if ($bridge === null) {
            return null;
        }

        $answer = $this->answer(fn () => $bridge->call('ratting-manager', 'ratting.getCorpGoneQuiet', $corporationId));
        if ($answer === null || empty($answer['tracked'])) {
            return null;
        }

        return $answer;
    }

    /**
     * The player on a Gone quiet list that the character belongs to, as main
     * or alt, or null when they are not on it.
     */
    public static function goneQuietPlayer(array $goneQuiet, int $characterId): ?array
    {
        foreach ($goneQuiet['players'] ?? [] as $player) {
            if (!is_array($player)) {
                continue;
            }
            $ids = array_map('intval', $player['character_ids'] ?? []);
            if ((int) ($player['main_id'] ?? 0) === $characterId || in_array($characterId, $ids, true)) {
                return $player;
            }
        }

        return null;
    }

    /**
     * The corporation's cut of ratting as Ratting Manager counts it against
     * what the corporation journal holds, for each window in months. Ratting
     * Manager learns a cut from a pilot's own journal too, so it can know of
     * a cut the corporation journal is missing.
     *
     * @param int[] $windows
     * @return array|null null when Ratting Manager cannot answer for the corporation
     */
    public function corpCutCheck(int $corporationId, array $windows = [1, 3, 6]): ?array
    {
        $rows = [];
        $asOf = null;

        foreach ($windows as $months) {
            $answer = $this->corpRatters($corporationId, (int) $months);
            if ($answer === null) {
                return null;
            }
            $asOf = $answer['as_of'] ?? null;

            $expected = ['bounty' => 0.0, 'ess' => 0.0, 'corp_tax' => 0.0, 'estimated' => 0.0];
            foreach ($answer['characters'] ?? [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach ($expected as $key => $sum) {
                    $expected[$key] = $sum + (float) ($row[$key] ?? 0);
                }
            }

            // Ratting Manager counts only what it has imported, so the journal
            // is read up to the same moment.
            $from = (string) ($answer['from'] ?? '');
            $until = (string) ($answer['to'] ?? '');
            if ($asOf !== null && strtotime((string) $asOf) !== false && strtotime((string) $asOf) < strtotime($until)) {
                $until = date('Y-m-d H:i:s', strtotime((string) $asOf));
            }
            $landed = $this->journalCut($corporationId, $from, $until);
            $landedTotal = $landed['bounty'] + $landed['ess'];

            $rows[] = [
                'months'         => (int) $months,
                'from'           => $from,
                'to'             => $until,
                'pilots'         => count($answer['characters'] ?? []),
                'pilot_bounty'   => round($expected['bounty'], 2),
                'pilot_ess'      => round($expected['ess'], 2),
                'estimated'      => round($expected['estimated'], 2),
                'expected_cut'   => round($expected['corp_tax'], 2),
                'landed_bounty'  => round($landed['bounty'], 2),
                'landed_ess'     => round($landed['ess'], 2),
                'landed_cut'     => round($landedTotal, 2),
                'gap'            => round($expected['corp_tax'] - $landedTotal, 2),
            ];
        }

        return ['as_of' => $asOf, 'windows' => $rows];
    }

    /**
     * What the corporation journal took as its cut between two moments, split
     * into bounties and ESS. Rows Ratting Manager would refuse as payments are
     * left out here too.
     *
     * @return array{bounty: float, ess: float}
     */
    private function journalCut(int $corporationId, string $from, string $until): array
    {
        $cut = ['bounty' => 0.0, 'ess' => 0.0];
        if ($from === '' || $until === '') {
            return $cut;
        }

        $byType = DB::table('corporation_wallet_journals')
            ->where('corporation_id', $corporationId)
            ->whereIn('ref_type', array_merge(...array_values(self::CUT_REF_TYPES)))
            ->where('amount', '>', 0)
            ->where('date', '>=', $from)
            ->where('date', '<', $until)
            ->groupBy('ref_type')
            ->selectRaw('ref_type, SUM(amount) AS total')
            ->pluck('total', 'ref_type');

        foreach (self::CUT_REF_TYPES as $stream => $refTypes) {
            foreach ($refTypes as $refType) {
                $cut[$stream] += (float) ($byType[$refType] ?? 0);
            }
        }

        return $cut;
    }

    /**
     * Manager Core's bridge when Ratting Manager has registered the
     * capability. The bridge's own call() logs a warning for a missing one,
     * which would fire on every page load where Ratting Manager is absent.
     */
    private function bridge(string $capability): ?object
    {
        if (!class_exists(\ManagerCore\Services\PluginBridge::class)) {
            return null;
        }

        try {
            $bridge = app(\ManagerCore\Services\PluginBridge::class);

            return $bridge->hasCapability('ratting-manager', $capability) ? $bridge : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The capability's answer, or null when it failed or Ratting Manager's first import is not done. */
    private function answer(callable $ask): ?array
    {
        try {
            $data = $ask();
        } catch (\Throwable $e) {
            Log::warning('[CorpWalletManager] Ratting Manager did not answer: ' . $e->getMessage());

            return null;
        }

        if (!is_array($data) || empty($data['ready'])) {
            return null;
        }

        return $data;
    }
}
