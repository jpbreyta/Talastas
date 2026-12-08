<?php

namespace App\Jobs;

use App\Models\IctInventory;
use App\Models\Institution;
use App\Models\InstitutionAnalytics;
use App\Services\GeminiService;
use App\Services\IctGapBaselineCalculator;
use App\Services\InternetConnectivityAssessment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class ProcessInstitutionAnalytics implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;
    public array $backoff = [10, 30, 60];
    protected string $processingStage = 'loading_data';

    public function __construct(
        public int $institutionId,
        public ?string $processingToken = null,
        public bool $includeSoftware = true
    ) {
    }

    public function handle(
        GeminiService $geminiService,
        IctGapBaselineCalculator $baselineCalculator
    ): void {
        $missingSchema = false;
        try {
            $missingSchema = !Schema::hasColumn('institution_analytics', 'ai_priorities');
            if ($missingSchema) {
                throw new RuntimeException('Analytics schema is out of date. Apply migration 2026_10_13_000000_add_ai_priorities_to_institution_analytics before retrying.');
            }
            $this->process($geminiService, $baselineCalculator);
        } catch (Throwable $exception) {
            Log::error('Institution analytics attempt failed.', [
                'institution_id' => $this->institutionId,
                'processing_token' => $this->processingToken,
                'stage' => $this->processingStage,
                'exception' => $exception,
            ]);
            // A missing migration cannot be corrected by another queue attempt.
            if ($missingSchema && $this->job) {
                $this->fail($exception);
                return;
            }
            throw $exception;
        }
    }

    protected function process(
        GeminiService $geminiService,
        IctGapBaselineCalculator $baselineCalculator
    ): void {
        $institution = Institution::query()
            ->with([
                'barangay',
                'ictInventory.component',
                'institutionAnalytics',
                'internetConnections',
            ])
            ->find($this->institutionId);

        if (!$institution) {
            Log::warning(
                'Institution analytics job skipped because the institution was not found.',
                ['institution_id' => $this->institutionId]
            );
            return;
        }

        if (!in_array($institution->type, ['School', 'Barangay Hall'], true)) {
            Log::info(
                'Institution analytics skipped because the institution type is outside the approved capstone scope.',
                [
                    'institution_id' => $institution->id,
                    'institution_type' => $institution->type,
                ]
            );
            return;
        }

        $processingQuery = InstitutionAnalytics::query()
            ->where('institution_id', $institution->id);

        if ($this->processingToken !== null) {
            $processingQuery->where(
                'processing_token',
                $this->processingToken
            );
        }

        $processingQuery->update([
            'processing_status' => 'processing',
            'processing_stage' => 'loading_data',
            'processing_error' => null,
        ]);

        $payload = $this->buildPythonPayload($institution);

        Log::info('Institution analytics payload prepared.', [
            'institution_id' => $institution->id,
            'processing_token' => $this->processingToken,
            'payload' => $this->diagnosticPayload($payload),
        ]);

        $this->updateProcessingStage(
            $institution->id,
            'python_scoring'
        );

        $pythonResult = $this->requestPythonAnalysis(
            $payload,
            $institution
        );

        $scoreSource = $pythonResult !== null ? 'python' : 'laravel_fallback';
        try {
            $scores = $pythonResult !== null
                ? $baselineCalculator->fromPythonResult($pythonResult, $payload)
                : $baselineCalculator->calculate($payload);
        } catch (\UnexpectedValueException $exception) {
            Log::error('Python analytics result failed local parity validation.', [
                'institution_id' => $institution->id,
                'error' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        // Keep a previously published usable result if a newer calculation has
        // no usable metrics at all. The failed/incomplete run remains visible
        // in logs and processing state but cannot erase the last good assessment.
        if (($scores['result_completeness'] ?? null) === 'unavailable') {
            $existing = InstitutionAnalytics::query()
                ->where('institution_id', $institution->id)
                ->where('processing_status', 'completed')
                ->where('risk_level', 'assessed')
                ->whereBetween('gap_score', [0, 100])
                ->first();

            if ($existing) {
                Log::warning('Unavailable analytics result was not published over the previous complete assessment.', [
                    'institution_id' => $institution->id,
                    'processing_token' => $this->processingToken,
                ]);
                return;
            }
        }

        Log::info('Deterministic analytics scores ready.', [
            'institution_id' => $institution->id,
            'score_source' => $scoreSource,
            'scores' => $scores,
        ]);

        $planningEvidence = $this->buildAiPlanningEvidence(
            $institution,
            $payload,
            $scores
        );

        $this->updateProcessingStage(
            $institution->id,
            'ai_prescriptive'
        );

        Log::info('AI prescriptive analytics input prepared.', [
            'institution_id' => $institution->id,
            'calculated_scores' => $scores,
            'planning_evidence' => $planningEvidence,
        ]);

        try {
            $aiResult = $geminiService->analyzeInfrastructure($institution, $scores, $planningEvidence);
        } catch (Throwable $exception) {
            Log::warning('AI interpretation unavailable; preserving deterministic results.', ['institution_id' => $institution->id]);
            $aiResult = ['infrastructure_narrative' => null, 'policy_recommendation' => null,
                'recommendations_detail' => ['ai_status' => 'unavailable']];
        }

        $aiResult = $geminiService->validateGeneratedRecommendations(
            $institution,
            $aiResult,
            $scores,
            $planningEvidence
        );
        // The narrative always comes from the verified structured assessment;
        // a language model response is never published as a numerical source.
        $aiResult['infrastructure_narrative'] = $this->buildAssessmentNarrative(
            $scores
        );

        Log::info('AI prescriptive analytics result received.', [
            'institution_id' => $institution->id,
            'provider' =>
                data_get(
                    $aiResult,
                    'recommendations_detail.provider'
                ),
            'ai_status' =>
                data_get(
                    $aiResult,
                    'recommendations_detail.ai_status'
                ),
            'method' =>
                data_get(
                    $aiResult,
                    'recommendations_detail.method'
                ),
        ]);

        $recommendationDetails = array_merge(
            $aiResult['recommendations_detail'] ?? [],
            [
                'score_source' => $scoreSource,
                'python_service_used' => $scoreSource === 'python',
                'assessment' => $scores,
                'decision_support_version' => '4.2-explicit-analytics-inputs',
                'connectivity_assessment' => app(InternetConnectivityAssessment::class)->assess($payload),
                'network_measurement_reference' => [
                    'standard' => 'ITU-T Y.1540',
                    'url' => 'https://www.itu.int/rec/T-REC-Y.1540/en',
                    'role' => 'Network performance measurement guidance; the shortfall formula and aggregation are TALASTAS methodology.',
                ],
                'calculation_scope' => app(\App\Services\InventoryCalculationScope::class)->describe($this->includeSoftware ?? true),
                'methodology' => [
                    'infrastructure_deficit' =>
                        'General Defective / Total applicable inventory units x 100. Both inputs must be recorded and valid across included rows; unknown values are not inferred.',
                    'connectivity_divide' =>
                        'Treat the numeric acquired speed recorded in Plan as Mbps. For each connection, calculate download and upload shortfall as max(acquired Mbps - measured Mbps, 0) / acquired Mbps x 100, then average the two. Connectivity Divide is the mean of connection scores only when every reported connection has an acquired speed and both measured speeds; explicit no Internet service = 100%.',
                    'technological_obsolescence_proxy' =>
                        'Retired applicable units / Total applicable units x 100.',
                    'overall_ict_gap' =>
                        'Arithmetic mean of available Infrastructure Deficit, Connectivity Divide, and Technological Obsolescence Proxy metrics. Missing values are excluded, never converted to zero; completeness and included metrics are recorded in assessment metadata.',
                ],
            ]
        );

        if ($this->processingToken !== null) {
            $isCurrentRun = InstitutionAnalytics::query()
                ->where('institution_id', $institution->id)
                ->where(
                    'processing_token',
                    $this->processingToken
                )
                ->exists();

            if (!$isCurrentRun) {
                Log::info(
                    'Institution analytics result discarded because a newer run superseded it.',
                    [
                        'institution_id' => $institution->id,
                        'processing_token' => $this->processingToken,
                    ]
                );

                return;
            }
        }

        $this->updateProcessingStage(
            $institution->id,
            'saving_results'
        );

        $published = DB::transaction(function () use (
            $institution,
            $scores,
            $aiResult,
            $recommendationDetails,
            $payload,
            $scoreSource
        ): bool {
            // Serialize result publication with inventory edits and invalidation.
            $currentInstitution = Institution::whereKey($institution->id)->lockForUpdate()->firstOrFail();
            $currentInstitution->load(['ictInventory.component', 'internetConnections']);
            if ($this->buildPythonPayload($currentInstitution) !== $payload) {
                throw new RuntimeException('Source data changed during calculation; request a new calculation.');
            }
            if ($this->processingToken !== null && !InstitutionAnalytics::where('institution_id', $institution->id)
                ->where('processing_token', $this->processingToken)->exists()) {
                return false;
            }
            InstitutionAnalytics::query()->updateOrCreate(
                ['institution_id' => $institution->id],
                [
                    'gap_score' => $scores['gap_score'],
                    'risk_level' => $scores['risk_level'],

                    'infrastructure_deficit_score' => $scores['infrastructure_deficit_score'],
                    'connectivity_divide_score' => $scores['connectivity_divide_score'],
                    'technological_obsolescence_score' => $scores['technological_obsolescence_score'],

                    'infrastructure_narrative' => $aiResult['infrastructure_narrative'],
                    'policy_recommendation' => $aiResult['policy_recommendation'],
                    'recommendations_detail' => $recommendationDetails,
                    'ai_priorities' => $recommendationDetails['priorities'] ?? [],
                    'analysis_date' => now(),

                    'processing_token' =>
                        $this->processingToken,
                    'processing_status' => 'completed',
                    'processing_stage' => 'completed',
                    'processing_completed_at' => now(),
                    'processing_error' => null,
                ]
            );
            return true;
        });
        if (!$published) {
            return;
        }
        Log::info('Institution analytics results persisted.', [
            'institution_id' => $institution->id,
            'processing_token' => $this->processingToken,
            'stage' => 'completed',
        ]);
    }

    protected function updateProcessingStage(
        int $institutionId,
        string $stage
    ): void {
        $this->processingStage = $stage;
        $query = InstitutionAnalytics::query()
            ->where(
                'institution_id',
                $institutionId
            );

        if ($this->processingToken !== null) {
            $query->where(
                'processing_token',
                $this->processingToken
            );
        }

        $query->update([
            'processing_stage' => $stage,
        ]);
    }

    protected function buildAssessmentNarrative(array $scores): string
    {
        $totals = data_get($scores, 'inventory_inputs.totals', []);
        $inventoryRows = data_get($scores, 'inventory_inputs.rows', []);
        $unavailable = $scores['unavailable_reasons'] ?? [];
        $parts = [];

        foreach ($inventoryRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? '')) ?: 'Applicable inventory';
            if (is_numeric($row['defective_count'] ?? null) && (int) $row['defective_count'] > 0) {
                $parts[] = $label.' has '.number_format((int) $row['defective_count']).' recorded generally defective unit(s).';
            }
            if (is_numeric($row['retired_count'] ?? null) && (int) $row['retired_count'] > 0) {
                $parts[] = $label.' has '.number_format((int) $row['retired_count']).' recorded retired unit(s).';
            }
        }

        $metrics = [
            [
                'score' => 'infrastructure_deficit_score',
                'numerator' => 'defective_count',
                'denominator' => 'total_count',
                'label' => 'Infrastructure Deficit',
                'numerator_label' => 'generally defective applicable units',
                'denominator_label' => 'total applicable units',
                'required_inputs' => ['total_count', 'defective_count'],
            ],
            [
                'score' => 'technological_obsolescence_score',
                'numerator' => 'retired_count',
                'denominator' => 'total_count',
                'label' => 'Retirement Proxy',
                'numerator_label' => 'retired applicable units',
                'denominator_label' => 'total applicable units',
                'required_inputs' => ['total_count', 'retired_count'],
            ],
        ];

        foreach ($metrics as $metric) {
            $score = $scores[$metric['score']] ?? null;
            $numerator = $totals[$metric['numerator']] ?? null;
            $denominator = $totals[$metric['denominator']] ?? null;
            if (is_numeric($score) && is_numeric($numerator) && is_numeric($denominator)) {
                $parts[] = sprintf(
                    '%s is %s%%, based on %s %s among %s %s.',
                    $metric['label'],
                    number_format((float) $score, 2, '.', ''),
                    number_format((int) $numerator),
                    $metric['numerator_label'],
                    number_format((int) $denominator),
                    $metric['denominator_label']
                );
            } else {
                $missingRow = collect($inventoryRows)->first(function ($row) use ($metric): bool {
                    if (! is_array($row)) {
                        return false;
                    }
                    return collect($metric['required_inputs'])->contains(fn ($field) => ! is_numeric($row[$field] ?? null));
                });
                if (is_array($missingRow)) {
                    $missingField = collect($metric['required_inputs'])->first(fn ($field) => ! is_numeric($missingRow[$field] ?? null));
                    $missingLabel = match ($missingField) {
                        'active_count' => 'Active count',
                        'defective_count' => 'Defective count',
                        'total_count' => 'Total count',
                        'retired_count' => 'Retired count',
                        default => 'Required inventory count',
                    };
                    $rowLabel = trim((string) ($missingRow['label'] ?? '')) ?: 'an applicable inventory row';
                    $reason = $missingLabel.' is missing or invalid for '.$rowLabel.'.';
                } else {
                    $reason = $unavailable[$metric['score']] ?? 'required inventory counts are missing or invalid.';
                }
                $parts[] = $metric['label'].' could not be assessed because '.$reason;
            }
        }

        $connectivity = $scores['connectivity_divide_score'] ?? null;
        if (is_numeric($connectivity)) {
            $parts[] = 'Connectivity Divide is '.number_format((float) $connectivity, 2, '.', '').'%, using the recorded connection measurements.';
        } else {
            $reason = $unavailable['connectivity_divide_score'] ?? 'required Internet connection measurements are missing or invalid.';
            $parts[] = 'Connectivity Divide could not be assessed because '.$reason;
        }

        $overall = $scores['gap_score'] ?? null;
        if (is_numeric($overall)) {
            $completeness = $scores['result_completeness'] ?? 'complete';
            $coverage = $scores['metric_coverage'] ?? '3 of 3 metrics';
            $label = $completeness === 'partial' ? 'PARTIAL Overall ICT Gap' : 'Overall ICT Gap';
            $parts[] = $label.' is '.number_format((float) $overall, 2, '.', '').'% ('.$coverage.').' .
                ' This is the arithmetic mean of the available assessment dimensions only.';
        } else {
            $parts[] = 'Overall ICT Gap is UNAVAILABLE because none of the assessment dimensions could be calculated.';
        }

        return implode(' ', $parts);
    }

    protected function pythonServicePayload(
        array $payload
    ): array {
        $servicePayload = collect($payload)
            ->only([
                'id',
                'has_internet_connection',
                'bandwidth_allocation_mbps',
                'download_speed_mbps',
                'internet_connections',
                'reported_internet_connection_count',
                'total_applicable_inventory_count',
                'active_applicable_inventory_count',
                'retired_applicable_inventory_count',
                'defective_applicable_inventory_count',
                'functional_applicable_inventory_count',
                'inventory_invalid_inputs',
                'inventory',
                'inventory_coverage',
                'missing_expected_inventory',
                            ])
            ->all();
        if (($servicePayload['inventory_invalid_inputs'] ?? []) === []) {
            unset($servicePayload['inventory_invalid_inputs']);
        }
        return $servicePayload;
    }

    protected function diagnosticPayload(
        array $payload
    ): array {
        return [
            ...$this->pythonServicePayload($payload),
            'inventory_scope_audit' => $payload['inventory_scope_audit'] ?? null,
            'inventory' => collect(
                $payload['inventory'] ?? []
            )
                ->map(fn ($item) => is_array($item)
                    ? collect($item)
                        ->only([
                            'label',
                            'total_count',
                            'active_count',
                            'retired_count',
                            'functional_count',
                            'defective_count',
                        ])
                        ->all()
                    : $item
                )
                ->values()
                ->all(),
        ];
    }

    protected function requestPythonAnalysis(
        array $payload,
        Institution $institution
    ): ?array {
        $requestPayload =
            $this->pythonServicePayload($payload);

        $baseUrl = rtrim(
            (string) config(
                'services.python_analytics.url'
            ),
            '/'
        );

        Log::info('Python analytics request starting.', [
            'institution_id' => $institution->id,
            'url' => $baseUrl . '/analyze',
            'payload' => $requestPayload,
        ]);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->connectTimeout(3)
                ->timeout((int) config('services.python_analytics.timeout', 15))
                ->retry(2, 250, null, false)
                ->post(
                    $baseUrl . '/analyze',
                    $requestPayload
                );

            if (!$response->successful()) {
                if ($response->status() >= 400 && $response->status() < 500) {
                    throw new \UnexpectedValueException('Python rejected calculation inputs; local fallback is prohibited.');
                }
                $this->logPythonFailure($response, $institution);
                return null;
            }

            $data = $response->json();

            Log::info('Python analytics request completed.', [
                'institution_id' => $institution->id,
                'status' => $response->status(),
                'response_type' => get_debug_type($data),
                'response_keys' => is_array($data) ? array_keys($data) : [],
            ]);

            if (!is_array($data)) {
                Log::warning(
                    'Python analytics returned an invalid successful response.',
                    ['institution_id' => $institution->id, 'status' => $response->status(), 'response_type' => get_debug_type($data)]
                );
                throw new \UnexpectedValueException('Python analytics returned an invalid successful response.');
            }

            $rules = [
                'institution_id' => 'required|integer|in:'.$institution->id,
                'risk_level' => 'required|in:assessed,insufficient_data',
                'assessment_status' => 'required|in:assessed,insufficient_data',
                'processing_status' => 'required|in:completed',
                'result_completeness' => 'required|in:complete,partial,unavailable',
                'included_metrics' => 'present|array',
                'included_metrics.*' => 'required|in:infrastructure_deficit_score,connectivity_divide_score,technological_obsolescence_score',
                'metric_coverage' => 'required|string',
                'missing_inputs' => 'present|array',
                'invalid_inputs' => 'present|array',
                'unavailable_reasons' => 'present|array',
                'inventory_inputs' => 'required|array',
            ];
            foreach (['gap_score', 'infrastructure_deficit_score', 'connectivity_divide_score', 'technological_obsolescence_score'] as $key) {
                $rules[$key] = 'present|nullable|numeric|between:0,100';
            }
            if (array_key_exists('internet_connections', $payload)) {
                $rules['connectivity_method'] = 'required|in:'.InternetConnectivityAssessment::METHOD;
            }
            foreach (['totals' => 'required|array', 'recorded_row_counts' => 'required|array', 'included_rows' => 'required|integer|min:0', 'coverage' => 'required|string', 'missing_expected_inventory' => 'present|array'] as $field => $rule) {
                $rules['inventory_inputs.'.$field] = $rule;
            }
            $rules['inventory_inputs.rows'] = 'required|array';
            $rules['inventory_inputs.rows.*'] = 'array:label,total_count,active_count,retired_count,functional_count,defective_count';
            $rules['inventory_inputs.rows.*.label'] = 'present|nullable|string';
            foreach (['total_count', ...\App\Services\InventoryCounts::AVAILABILITY_FIELDS] as $field) {
                $rules['inventory_inputs.rows.*.'.$field] = 'present|nullable|integer|min:0';
            }
            if (($data['success'] ?? true) === false || isset($data['error'])) {
                throw new \UnexpectedValueException('Python rejected the assessment; local fallback is prohibited.');
            }
            $validation = Validator::make($data, $rules);
            if ($validation->fails() || ($data['success'] ?? true) === false || isset($data['error'])) {
                Log::error('Python analytics returned an invalid successful response.', [
                    'institution_id' => $institution->id,
                    'status' => $response->status(),
                    'response_keys' => array_keys($data),
                    'invalid_fields' => $validation->errors()->keys(),
                ]);
                throw new \UnexpectedValueException('Python analytics returned an invalid successful response: '.implode(', ', $validation->errors()->keys()).'.');
            }

            if ($data['risk_level'] !== $data['assessment_status']) {
                throw new \UnexpectedValueException('Python analytics returned inconsistent assessment status values.');
            }

            $expectedCount = count($data['included_metrics']);
            $expectedCompleteness = $expectedCount === 3 ? 'complete' : ($expectedCount > 0 ? 'partial' : 'unavailable');
            if ($data['result_completeness'] !== $expectedCompleteness
                || $data['metric_coverage'] !== $expectedCount.' of 3 metrics'
                || count(array_unique($data['included_metrics'])) !== $expectedCount
                || ($data['result_completeness'] === 'complete' && $data['risk_level'] !== 'assessed')
                || ($data['result_completeness'] !== 'complete' && $data['risk_level'] !== 'insufficient_data')) {
                throw new \UnexpectedValueException('Python analytics returned inconsistent completeness metadata.');
            }

            return $data;
        } catch (Throwable $exception) {
            if ($exception instanceof \UnexpectedValueException) { throw $exception; }
            if ($exception instanceof \Illuminate\Http\Client\RequestException
                && $exception->response->status() >= 400 && $exception->response->status() < 500) {
                throw new \UnexpectedValueException('Python rejected calculation inputs; local fallback is prohibited.', 0, $exception);
            }
            Log::warning(
                'Python analytics service was unavailable.',
                [
                    'institution_id' => $institution->id,
                    'error' => $exception->getMessage(),
                ]
            );
            return null;
        }
    }

    protected function logPythonFailure(
        Response $response,
        Institution $institution
    ): void {
        Log::warning(
            'Python analytics request failed.',
            [
                'institution_id' => $institution->id,
                'status' => $response->status(),
                'response_type' => get_debug_type($response->json()),
                'response_keys' => is_array($response->json()) ? array_keys($response->json()) : [],
            ]
        );
    }

    /**
     * Build the analytics payload only from values obtained by the approved
     * TALASTAS institution profile, ICT inventory and connectivity source data.
     */
    protected function buildPythonPayload(
        Institution $institution
    ): array {
        $inventory = $institution->ictInventory;

        $applicable = $inventory->filter(
            fn (IctInventory $item): bool =>
                app(\App\Services\InventoryCalculationScope::class)->includes($item, $this->includeSoftware ?? true)
        );
        $excludedInventory = $inventory->reject(
            fn (IctInventory $item): bool =>
                app(\App\Services\InventoryCalculationScope::class)->includes($item, $this->includeSoftware ?? true)
        )->map(function (IctInventory $item): array {
            $reason = match (true) {
                $item->component_type === 'software' && ! $this->includeSoftware => 'software_excluded_from_selected_scope',
                ! in_array($item->component_type, ['hardware', 'software', 'network'], true) => 'outside_selected_inventory_types',
                $item->component !== null && ! (bool) $item->component->counts_toward_infrastructure => 'component_flag_excludes_row',
                default => 'excluded_by_selected_scope',
            };
            return [
                'asset_id' => $item->getKey(),
                'component_type' => $item->component_type,
                'component_key' => $item->component?->key,
                'reason' => $reason,
            ];
        })->values()->all();

        $institution->loadMissing('internetConnections');
        $connections = $institution->internetConnections->map(fn ($connection) =>
            app(InternetConnectivityAssessment::class)->prepareConnection($connection->getAttributes()))->values()->all();
        $reported = $institution->q10_number_of_connections;

        return [
            'inventory_invalid_inputs' => collect($applicable)->flatMap(function ($item) {
                $counts = collect(['total_count', ...\App\Services\InventoryCounts::AVAILABILITY_FIELDS])
                    ->mapWithKeys(fn ($field) => [$field => $item->{$field}])->all();
                return collect(\App\Services\InventoryCounts::errors($counts))
                    ->mapWithKeys(fn ($message, $field) => ['inventory.'.$item->getKey().'.'.$field => $message]);
            })->all(),
            'id' => $institution->id,
            'has_internet_connection' =>
                $institution->has_internet_connection,
            'reported_internet_connection_count' => $reported,
            'internet_connections' => $connections,
            'total_applicable_inventory_count' =>
                \App\Services\InventoryCounts::sum($applicable, 'total_count'),
            'active_applicable_inventory_count' =>
                \App\Services\InventoryCounts::sum($applicable, 'active_count'),
            'retired_applicable_inventory_count' =>
                \App\Services\InventoryCounts::sum($applicable, 'retired_count'),
            'defective_applicable_inventory_count' =>
                \App\Services\InventoryCounts::sum($applicable, 'defective_count'),
            // No catalog-wide applicability is established by the current schema.
            'inventory_coverage' => 'saved_applicable_rows',
            'missing_expected_inventory' => [],
            'functional_applicable_inventory_count' => \App\Services\InventoryCounts::sum($applicable, 'functional_count'),
            'applicable_inventory_record_count' => $applicable->count(),
            'inventory_scope_audit' => [
                'source_rows' => $inventory->count(),
                'included_rows' => $applicable->count(),
                'excluded_rows' => $excludedInventory,
            ],
            'availability_recorded_row_counts' => collect(\App\Services\InventoryCounts::AVAILABILITY_FIELDS)->mapWithKeys(
                fn ($field) => [$field => $applicable->whereNotNull($field)->count()]
            )->all(),
            'inventory' => $applicable
                ->map(function (IctInventory $item): array {
                    return [
                        'label' => $item->asset_name,
                        'total_count' => $item->total_count,
                        'active_count' => $item->active_count,
                        'retired_count' => $item->retired_count,
                        'functional_count' => $item->functional_count,
                        'defective_count' => $item->defective_count,
                        'functional_count_recorded' => $item->functional_count_recorded,
                    ];
                })
                ->values()
                ->all(),
        ];
    }

    protected function buildAiPlanningEvidence(
        Institution $institution,
        array $payload,
        array $scores
    ): array {
        $components = collect($payload['inventory'] ?? []);

        return [
            'scope' => [
                'calculation' => app(\App\Services\InventoryCalculationScope::class)->describe($this->includeSoftware ?? true),
                'institution' => $institution->name,
                'institution_type' => $institution->type,
                'barangay' => $institution->barangay?->name,
            ],
            'inventory_status' => ($payload['applicable_inventory_record_count'] ?? count($payload['inventory'] ?? [])) === 0
                ? 'unrecorded'
                : ($payload['total_applicable_inventory_count'] === 0 ? 'confirmed_zero' : 'recorded'),
            'availability_recorded_row_counts' => $payload['availability_recorded_row_counts'] ?? [],
            'availability_status' => $components->every(fn ($item) => collect(\App\Services\InventoryCounts::AVAILABILITY_FIELDS)->every(fn ($field) => isset($item[$field]))) && $components->isNotEmpty()
                ? 'Availability Recorded' : 'Availability Not Recorded or Partially Recorded',
            'inventory_totals' => [
                'total' =>
                    $payload['total_applicable_inventory_count'],
                'active' =>
                    $payload['active_applicable_inventory_count'],
                'retired' =>
                    $payload['retired_applicable_inventory_count'],
                'functional' => $components->isNotEmpty() && $components->every(fn (array $item): bool => isset($item['functional_count']))
                    ? (int) $components->sum('functional_count') : null,
                'defective' => $payload['defective_applicable_inventory_count'],
            ],
            'connectivity' => [
                'has_internet_connection' =>
                    $payload['has_internet_connection'],
                ...app(InternetConnectivityAssessment::class)->assess($payload),
            ],
            'top_defective_components' => $components
                ->filter(
                    fn (array $item): bool =>
                        (int) ($item['defective_count'] ?? 0) > 0
                )
                ->sortByDesc('defective_count')
                ->take(5)
                ->values()
                ->all(),
            'top_retired_components' => $components
                ->filter(
                    fn (array $item): bool =>
                        (int) ($item['retired_count'] ?? 0) > 0
                )
                ->sortByDesc('retired_count')
                ->take(5)
                ->values()
                ->all(),
            'deterministic_scores' => [
                'overall_ict_gap' => $scores['gap_score'],
                'infrastructure_deficit' =>
                    $scores['infrastructure_deficit_score'],
                'connectivity_divide' =>
                    $scores['connectivity_divide_score'],
                'technological_obsolescence_proxy' =>
                    $scores['technological_obsolescence_score'],
            ],
        ];
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Institution analytics job failed permanently.', [
            'institution_id' => $this->institutionId,
            'processing_token' => $this->processingToken,
            'stage' => $this->processingStage,
            'exception' => $exception,
        ]);
        $query = InstitutionAnalytics::query()
            ->where('institution_id', $this->institutionId);

        if ($this->processingToken !== null) {
            $query->where(
                'processing_token',
                $this->processingToken
            );
        }

        try {
            $query->update([
                'processing_status' => 'failed',
                'processing_stage' => 'failed',
                'processing_completed_at' => now(),
                'processing_error' => mb_substr(
                    $exception->getMessage(),
                    0,
                    2000
                ),
            ]);
        } catch (Throwable $statusException) {
            Log::error('Institution analytics failed-state persistence failed.', [
                'institution_id' => $this->institutionId,
                'processing_token' => $this->processingToken,
                'exception' => $statusException,
            ]);
            throw $statusException;
        }
    }
}
