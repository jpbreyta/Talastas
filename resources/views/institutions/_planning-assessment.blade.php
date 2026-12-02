@php
    $storedAssessment = $recommendationDetails['assessment'] ?? null;
    $assessmentKeys = ['gap_score', 'infrastructure_deficit_score', 'connectivity_divide_score', 'technological_obsolescence_score'];
    // Never present a stale snapshot as current or infer sections from narrative wording.
    $hasStructuredAssessment = is_array($storedAssessment)
        && is_array(data_get($storedAssessment, 'inventory_inputs.rows'))
        && filled($analytics->infrastructure_narrative)
        && $analytics->processing_stage !== 'outdated'
        && collect($assessmentKeys)->every(function ($key) use ($storedAssessment, $analytics) {
            $stored = $storedAssessment[$key] ?? null;
            $current = $analytics->{$key};
            return ($stored === null && $current === null)
                || (is_numeric($stored) && is_numeric($current) && (float) $stored === (float) $current);
        });
@endphp

@if ($hasStructuredAssessment)
    @php
        $assessmentRows = collect(data_get($storedAssessment, 'inventory_inputs.rows', []))
            ->filter(fn ($row) => is_array($row));
        $recordedConnectivity = $recommendationDetails['connectivity_assessment'] ?? [];
        $unavailableReasons = $storedAssessment['unavailable_reasons'] ?? [];
        $assessmentIssues = collect($storedAssessment['invalid_inputs'] ?? [])
            ->merge(is_array($recordedConnectivity) ? ($recordedConnectivity['messages'] ?? []) : [])
            ->flatten()->filter(fn ($message) => is_string($message) && filled($message))
            ->reject(fn ($message) => in_array($message, $unavailableReasons, true))->unique();
        $hasUnavailableMetrics = $analytics->gap_score === null
            || $analytics->infrastructure_deficit_score === null
            || $analytics->connectivity_divide_score === null
            || $analytics->technological_obsolescence_score === null;
    @endphp

    <div class="space-y-3 text-sm leading-6">
        @if ($hasUnavailableMetrics)
            <section class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5" aria-label="Assessment limitations">
                <p class="text-xs font-semibold text-amber-900">Partial assessment</p>
                <p class="mt-1 text-xs leading-5 text-amber-900">
                    Some indicators could not be calculated from the recorded data. Treat available percentages as limited signals, not a complete ranking of need.
                </p>
                @if ($assessmentIssues->isNotEmpty())
                    <ul class="mt-2 list-disc space-y-1 pl-4 text-xs leading-5 text-amber-900">
                        @foreach ($assessmentIssues->take(2) as $issue)
                            <li>{{ $issue }}</li>
                        @endforeach
                    </ul>
                @elseif ($analytics->connectivity_divide_score === null && filled($unavailableReasons['connectivity_divide_score'] ?? null))
                    <p class="mt-1 text-xs leading-5 text-amber-900">{{ $unavailableReasons['connectivity_divide_score'] }}</p>
                @endif
            </section>
        @endif

        <p class="text-xs leading-5 text-gray-700">
            @if ($analytics->gap_score === null)
                Overall ICT Gap is unavailable because some required inputs are missing or invalid.
            @else
                Overall ICT Gap is {{ number_format((float) $analytics->gap_score, 1) }}%.
            @endif
            Infrastructure Deficit is {{ $analytics->infrastructure_deficit_score === null ? 'unavailable' : number_format((float) $analytics->infrastructure_deficit_score, 1).'%' }};
            Connectivity Divide is {{ $analytics->connectivity_divide_score === null ? 'unavailable' : number_format((float) $analytics->connectivity_divide_score, 1).'%' }};
            and the Retirement Proxy is {{ $analytics->technological_obsolescence_score === null ? 'unavailable' : number_format((float) $analytics->technological_obsolescence_score, 1).'%' }}.
        </p>

        @if (is_numeric(data_get($recordedConnectivity, 'valid_connection_count')) && is_numeric(data_get($recordedConnectivity, 'reported_connection_count')))
            <p class="text-xs text-gray-600">Valid connectivity assessments: {{ number_format($recordedConnectivity['valid_connection_count']) }} of {{ number_format($recordedConnectivity['reported_connection_count']) }} reported connections.</p>
        @endif

    </div>
@else
    <p class="max-w-prose whitespace-pre-line text-sm leading-7 text-gray-600">{{ $analytics->infrastructure_narrative ?: 'No planning assessment is available yet.' }}</p>
@endif
