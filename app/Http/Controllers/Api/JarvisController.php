<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Goal;
use App\Services\ReportService;
use App\Services\WealthEngine;
use Illuminate\Http\Request;

/**
 * Vue agrégée pour l'assistant Jarvis (jeton « jarvis:read »).
 *
 * Règle de confidentialité : uniquement des montants et des catégories techniques
 * (types de comptes, classes d'actifs). Jamais de libellé ou de note d'opération,
 * de nom de compte, d'établissement ni de catégorie de dépense.
 */
class JarvisController extends Controller
{
    /** Plafonds de versement réglementaires (France). */
    private const CEILINGS = [
        'livret_a' => ['label' => 'Livret A', 'ceiling' => 22950, 'basis' => 'solde'],
        'ldds' => ['label' => 'LDDS', 'ceiling' => 12000, 'basis' => 'solde'],
        'lep' => ['label' => 'LEP', 'ceiling' => 10000, 'basis' => 'solde'],
        'pel' => ['label' => 'PEL', 'ceiling' => 61200, 'basis' => 'solde'],
        'pea' => ['label' => 'PEA', 'ceiling' => 150000, 'basis' => 'versements'],
        'pea_pme' => ['label' => 'PEA-PME', 'ceiling' => 225000, 'basis' => 'versements'],
    ];

    public function snapshot(Request $request)
    {
        $user = $request->user();
        $engine = WealthEngine::for($user);
        $reports = new ReportService($user, $engine);
        $nw = $engine->netWorth();

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'currency' => 'EUR',
            'net_worth' => [
                'total' => $nw['net_worth'],
                'assets' => $nw['assets'],
                'liabilities' => $nw['liabilities'],
                'by_group' => $nw['by_group'],
                'by_account_type' => $nw['by_type'],
            ],
            'allocation' => $this->allocation($engine),
            'savings_rate_3m' => $this->savingsRate($reports),
            'target_allocation_gap' => $this->targetGap($engine, $user->profile['target_allocation'] ?? null),
            'goals' => $this->goals($user->id, $engine),
            'regulatory_ceilings' => $this->ceilings($engine),
        ]);
    }

    /** Répartition par classe d'actifs (positions + liquidités + immobilier). */
    private function allocation(WealthEngine $engine): array
    {
        $alloc = $engine->allocation();
        $total = array_sum(array_filter($alloc, fn ($v) => $v > 0));
        $out = [];
        foreach ($alloc as $class => $value) {
            $out[$class] = ['value' => $value, 'share_pct' => $total > 0 ? round($value / $total * 100, 1) : 0.0];
        }

        return ['total' => round($total, 2), 'by_class' => $out];
    }

    /** Taux d'épargne sur les 3 derniers mois complets. */
    private function savingsRate(ReportService $reports): array
    {
        $months = array_slice($reports->cashflow(4), 0, 3);
        $income = array_sum(array_column($months, 'income'));
        $expense = array_sum(array_column($months, 'expense'));

        return [
            'income' => round($income, 2),
            'expense' => round($expense, 2),
            'savings' => round($income - $expense, 2),
            'rate_pct' => $income > 0 ? round(($income - $expense) / $income * 100, 1) : null,
            'months' => array_map(fn ($m) => [
                'month' => $m['month'], 'income' => $m['income'], 'expense' => $m['expense'], 'rate_pct' => $m['savings_rate'],
            ], $months),
        ];
    }

    /**
     * Écart à l'allocation cible, si l'utilisateur en a défini une
     * (profil : target_allocation = { classe: pourcentage }). Sinon null.
     */
    private function targetGap(WealthEngine $engine, mixed $target): ?array
    {
        if (! is_array($target) || ! $target) {
            return null;
        }
        $alloc = $engine->allocation();
        $total = array_sum(array_filter($alloc, fn ($v) => $v > 0));
        $rows = [];
        foreach (array_unique(array_merge(array_keys($target), array_keys($alloc))) as $class) {
            $targetPct = (float) ($target[$class] ?? 0);
            $actualPct = $total > 0 ? ($alloc[$class] ?? 0) / $total * 100 : 0.0;
            $rows[$class] = [
                'target_pct' => round($targetPct, 1),
                'actual_pct' => round($actualPct, 1),
                'gap_pct' => round($actualPct - $targetPct, 1),
                'gap_value' => round(($actualPct - $targetPct) / 100 * $total, 2),
            ];
        }

        return ['total' => round($total, 2), 'by_class' => $rows];
    }

    /** Objectifs et avancement (nom de l'objectif, montants, échéance). */
    private function goals(int $userId, WealthEngine $engine): array
    {
        return Goal::where('user_id', $userId)->orderBy('priority')->get()->map(function (Goal $g) use ($engine) {
            $p = GoalController::progress($g, $engine);

            return [
                'name' => $g->name,
                'priority' => $g->priority,
                'target_amount' => $g->target_amount,
                'target_date' => $g->target_date?->format('Y-m-d'),
                'current' => $p['current'],
                'remaining' => $p['remaining'],
                'percent' => $p['percent'],
                'monthly_needed' => $p['monthly_needed'],
                'reached' => $p['reached'],
            ];
        })->all();
    }

    /** Plafonds réglementaires et marge restante, par type d'enveloppe (sans nom de compte). */
    private function ceilings(WealthEngine $engine): array
    {
        $rows = [];
        $peaDeposits = 0.0;
        foreach ($engine->accounts as $a) {
            if ($a->is_archived || ! isset(self::CEILINGS[$a->type])) {
                continue;
            }
            $meta = self::CEILINGS[$a->type];
            $used = $meta['basis'] === 'versements' ? $engine->grossDeposits($a) : max(0.0, $engine->cashBalance($a));
            if ($a->type === 'pea') {
                $peaDeposits += $used;
            }
            $rows[] = ['type' => $a->type, 'label' => $meta['label'], 'basis' => $meta['basis'], 'ceiling' => $meta['ceiling'], 'used' => round($used, 2)];
        }
        foreach ($rows as &$r) {
            // Le plafond du PEA-PME est commun avec le PEA (225 000 € cumulés).
            $cap = $r['type'] === 'pea_pme' ? $r['ceiling'] - $peaDeposits : $r['ceiling'];
            $r['remaining'] = round(max(0.0, $cap - $r['used']), 2);
            $r['used_pct'] = round(min(100.0, $r['used'] / $r['ceiling'] * 100), 1);
        }

        return $rows;
    }
}
