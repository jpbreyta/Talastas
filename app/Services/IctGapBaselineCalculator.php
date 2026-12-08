<?php

namespace App\Services;

class IctGapBaselineCalculator
{
    public function calculate(array $payload): array
    {
        $fields = ['total', 'active', 'retired', 'functional', 'defective'];
        $rows = $payload['inventory'] ?? [array_combine(
            array_map(fn ($field) => $field.'_count', $fields),
            array_map(fn ($field) => $payload[$field.'_applicable_inventory_count'] ?? null, $fields)
        )];
        $rows = array_map(function ($row) {
            $row['functional_count'] = InventoryCounts::functionalValue($row);
            return $row;
        }, $rows);
        $assessmentRows = array_map(function (array $row): array {
            $normalized = ['label' => $row['label'] ?? null];
            foreach (['total_count', ...InventoryCounts::AVAILABILITY_FIELDS] as $field) {
                $normalized[$field] = InventoryCounts::quantity($row[$field] ?? null);
            }
            return $normalized;
        }, $rows);
        $missing = [];
        $invalid = $payload['inventory_invalid_inputs'] ?? [];
        $errors = [];
        $inputs = [];
        $recorded = [];
        foreach ($fields as $field) {
            $column = $field.'_count';
            $values = array_map(fn ($row) => InventoryCounts::quantity($row[$column] ?? null), $rows);
            $recorded[$column] = count(array_filter($values, fn ($value) => $value !== null));
            $inputs[$column] = count($rows) > 0 && $recorded[$column] === count($rows) ? array_sum($values) : null;
        }
        foreach ($rows as $index => $row) {
            $errors[$index] = InventoryCounts::errors($row);
            foreach ($fields as $field) {
                $key = $field.'_count';
                if (($row[$key] ?? null) === null || $row[$key] === '') {
                    $missing[] = 'inventory.'.$index.'.'.$key;
                }
            }
            foreach ($errors[$index] as $field => $message) {
                $invalid['inventory.'.$index.'.'.$field] = $message;
            }
        }
        $infrastructureReason = $this->inventoryReason($rows, $errors, ['total_count', 'defective_count'], $payload);
        $retirementReason = $this->inventoryReason($rows, $errors, ['total_count', 'retired_count'], $payload);
        if ($infrastructureReason === null && $inputs['total_count'] === 0) {
            $infrastructureReason = 'Total count must be greater than zero.';
        }
        if ($retirementReason === null && $inputs['total_count'] === 0) {
            $retirementReason = 'Total count must be greater than zero.';
        }
        $infrastructure = $infrastructureReason === null
            ? round($inputs['defective_count'] / $inputs['total_count'] * 100, 2) : null;
        $retirement = $retirementReason === null
            ? round($inputs['retired_count'] / $inputs['total_count'] * 100, 2) : null;
        $connectivity = (new InternetConnectivityAssessment)->assess($payload);
        $connectivityReason = $connectivity['score'] === null
            ? ($connectivity['messages'][0] ?? 'Record complete Internet connection inputs.') : null;
        if ($connectivityReason !== null) {
            $missing[] = 'complete_internet_connection_inputs';
        }
        foreach ($connectivity['invalid_inputs'] ?? [] as $key => $message) {
            $invalid[$key] = $message;
        }
        $scores = [$infrastructure, $connectivity['score'], $retirement];
        $metricKeys = [
            'infrastructure_deficit_score',
            'connectivity_divide_score',
            'technological_obsolescence_score',
        ];
        $availableScores = array_values(array_filter($scores, fn ($score) => $score !== null));
        $includedMetrics = array_keys(array_filter(
            array_combine($metricKeys, $scores),
            fn ($score) => $score !== null
        ));
        $availableCount = count($availableScores);
        $completeness = match ($availableCount) {
            3 => 'complete',
            1, 2 => 'partial',
            default => 'unavailable',
        };
        $overall = $availableCount > 0 ? round(array_sum($availableScores) / $availableCount, 2) : null;
        $riskLevel = $completeness === 'complete' ? 'assessed' : 'insufficient_data';
        return [
            'gap_score' => $overall,
            'risk_level' => $riskLevel,
            'infrastructure_deficit_score' => $infrastructure,
            'connectivity_divide_score' => $connectivity['score'],
            'technological_obsolescence_score' => $retirement,
            'processing_status' => 'completed',
            'assessment_status' => $riskLevel,
            'result_completeness' => $completeness,
            'included_metrics' => $includedMetrics,
            'metric_coverage' => $availableCount.' of 3 metrics',
            'missing_inputs' => $missing,
            'invalid_inputs' => $invalid,
            'unavailable_reasons' => array_filter([
                'infrastructure_deficit_score' => $infrastructureReason,
                'connectivity_divide_score' => $connectivityReason,
                'technological_obsolescence_score' => $retirementReason,
            ], fn ($value) => $value !== null),
            'inventory_inputs' => ['totals' => $inputs, 'recorded_row_counts' => $recorded,
                'included_rows' => count($rows), 'coverage' => $payload['inventory_coverage'] ?? 'saved_applicable_rows',
                'missing_expected_inventory' => $payload['missing_expected_inventory'] ?? [],
                'rows' => $assessmentRows],
        ];
    }

    private function inventoryReason(array $rows, array $errors, array $required, array $payload): ?string
    {
        if (($payload['missing_expected_inventory'] ?? []) !== []) {
            return 'Record the expected applicable inventory: '.implode(', ', $payload['missing_expected_inventory']).'.';
        }
        if ($rows === []) {
            return 'Record inventory in the selected calculation scope.';
        }
        foreach ($rows as $index => $row) {
            foreach ($required as $field) {
                if (isset($errors[$index][$field])) {
                    return $errors[$index][$field];
                }
                $raw = $row[$field] ?? null;
                if ($raw === null || $raw === '') {
                    return match ($field) {
                        'defective_count' => 'Record Defective inventory counts.',
                        'total_count' => 'Record Total inventory counts.',
                        default => 'Record Retired inventory counts.',
                    };
                }
            }
        }
        return null;
    }

    public function fromPythonResult(array $result, array $payload): array
    {
        $local = $this->calculate($payload);
        foreach (['gap_score', 'infrastructure_deficit_score', 'connectivity_divide_score', 'technological_obsolescence_score'] as $field) {
            $pythonScore = $result[$field] ?? null;
            if ($pythonScore !== $local[$field]) {
                throw new \UnexpectedValueException('Python analytics result does not match the verified local calculation for '.$field.'.');
            }
        }
        foreach (['risk_level', 'assessment_status', 'processing_status', 'result_completeness', 'included_metrics', 'metric_coverage', 'missing_inputs', 'invalid_inputs', 'unavailable_reasons', 'inventory_inputs'] as $field) {
            if (($result[$field] ?? null) != $local[$field]) {
                throw new \UnexpectedValueException('Python analytics result does not match the verified local calculation for '.$field.'.');
            }
        }

        return array_replace($local, collect($result)->only([
            'gap_score', 'risk_level', 'infrastructure_deficit_score',
            'connectivity_divide_score', 'technological_obsolescence_score',
            'processing_status', 'assessment_status', 'result_completeness', 'included_metrics', 'metric_coverage', 'missing_inputs',
            'invalid_inputs', 'unavailable_reasons', 'inventory_inputs',
        ])->all());
    }
}
