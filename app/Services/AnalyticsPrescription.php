<?php

namespace App\Services;

use Illuminate\Support\Collection;

class AnalyticsPrescription
{
    public function build(Collection $records): array
    {
        $completeness = fn ($row): string => data_get($row->recommendations_detail, 'assessment.result_completeness')
            ?? ($row->risk_level === 'assessed'
                && $row->gap_score !== null
                && $row->infrastructure_deficit_score !== null
                && $row->connectivity_divide_score !== null
                && $row->technological_obsolescence_score !== null
                    ? 'complete'
                    : ($row->gap_score !== null ? 'partial' : 'unavailable'));
        $complete = $records->filter(fn ($row) => $completeness($row) === 'complete'
            && $row->risk_level === 'assessed'
            && $row->processing_status === 'completed'
            && $row->analysis_date !== null
            && $row->gap_score !== null
            && $row->gap_score >= 0
            && $row->gap_score <= 100
            && $row->infrastructure_deficit_score !== null
            && $row->connectivity_divide_score !== null
            && $row->technological_obsolescence_score !== null);
        $partial = $records->filter(fn ($row) => $completeness($row) === 'partial' && $row->processing_status === 'completed' && $row->gap_score !== null && $row->gap_score >= 0 && $row->gap_score <= 100);
        $unavailable = $records->filter(fn ($row) => $row->processing_status !== 'completed' || $completeness($row) === 'unavailable' || $row->gap_score === null || !is_numeric($row->gap_score) || $row->gap_score < 0 || $row->gap_score > 100);
        $dimensions = collect([
            'Infrastructure Deficit' => 'infrastructure_deficit_score',
            'Connectivity Divide' => 'connectivity_divide_score',
            'Technological Obsolescence Proxy' => 'technological_obsolescence_score',
        ])->map(fn ($field, $label) => ['label' => $label, 'score' => $records->filter(fn ($row) => $row->processing_status === 'completed' && is_numeric($row->{$field}) && $row->{$field} >= 0 && $row->{$field} <= 100)->avg($field)])
            ->filter(fn ($item) => $item['score'] !== null)->sortByDesc('score');
        $concern = $dimensions->first();
        $planningAction = match ($concern['label'] ?? null) {
            'Connectivity Divide' => 'Prioritize verifying Internet performance against identifiable advertised download speeds at institutions with measured shortfalls, then assess service improvements using the verified results.',
            'Infrastructure Deficit' => 'Prioritize inspecting recorded defective active ICT units and assessing repair options before proposing replacements.',
            'Technological Obsolescence Proxy' => 'Prioritize validating retired ICT inventory and reviewing replacement needs against current operational requirements; retirement alone does not establish equipment age.',
            default => 'Complete inventory and connectivity evidence before selecting an investment priority.',
        };
        $actionRecords = $records->filter(fn ($row) => $row->gap_score !== null || $row->infrastructure_deficit_score !== null || $row->connectivity_divide_score !== null || $row->technological_obsolescence_score !== null);
        $actions = $actionRecords->sortByDesc('gap_score')->flatMap(function ($row) {
            $details = $row->recommendations_detail ?? [];
            $priorities = $row->ai_priorities ?: ($details['priorities'] ?? []);
            if (!is_array($priorities)) {
                $priorities = [];
            }
            if ($priorities === [] && filled($row->policy_recommendation)) {
                $priorities = [['action' => $row->policy_recommendation]];
            }
            return collect($priorities)->map(fn ($item) => is_array($item) ? array_merge($item, ['action' => $item['action'] ?? $item['priority'] ?? null]) : [])
                ->filter(fn ($item) => is_string($item['action'] ?? null) && trim($item['action']) !== '')
                ->map(fn ($item) => [
                    'institution' => $row->institution?->name ?? 'Institution unavailable',
                    'action' => $item['action'],
                    'urgency' => $item['urgency'] ?? 'for review',
                    'source' => ($details['ai_status'] ?? '') === 'generated' ? 'AI recommendation' : 'Stored recommendation / fallback',
                ]);
        })->take(5)->values();

        return [
            'record_count' => $records->count(),
            'complete_count' => $complete->count(),
            'partial_count' => $partial->count(),
            'unavailable_count' => $unavailable->count(),
            'average_gap' => $complete->isEmpty() ? null : round($complete->avg('gap_score'), 2),
            'dimensions' => $dimensions->values()->all(),
            'summary' => $complete->isEmpty()
                ? sprintf('No complete ICT gap assessments are available. %d partial and %d unavailable records are present; use only their available indicators as limited evidence and complete the missing inventory or connectivity inputs.', $partial->count(), $unavailable->count())
                : sprintf('%d of %d selected analytics records have complete scores. The mean ICT gap of complete records is %.1f%%.%s%s', $complete->count(), $records->count(), $complete->avg('gap_score'), $concern ? sprintf(' The largest measured driver is %s (%.1f%%).', $concern['label'], $concern['score']) : '', $partial->isNotEmpty() || $unavailable->isNotEmpty() ? sprintf(' %d partial and %d unavailable records are excluded from the mean.', $partial->count(), $unavailable->count()) : ''),
            'actions' => $actions->all(),
            'next_step' => $records->count() > $complete->count()
                ? $planningAction . ' Validate incomplete inventory and bandwidth measurements before finalizing the investment plan.'
                : $planningAction . ' Confirm the institution actions with focal persons, assign responsible offices, and obtain cost estimates.',
        ];
    }
}
