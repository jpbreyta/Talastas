@extends('layouts.app')

@section('page-title', 'ICT Gap Analysis')
@section('page-icon', 'fa-chart-line')

@section('page-tools')
    @if(auth()->user()->isAdmin() || auth()->user()->isViewer())
        <a data-no-global-loader href="{{ route('analytics.report') }}" class="inline-flex items-center gap-2 rounded-lg bg-red-700 px-3 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-red-800">
            <i class="fa-solid fa-file-pdf" aria-hidden="true"></i>
            <span>LGU PDF Report</span>
        </a>
    @endif
@endsection

@section('page-status')
    <span class="analysis-status {{ is_numeric($averageGapScore) ? 'is-complete' : '' }}">
        <span aria-hidden="true"></span>
        {{ is_numeric($averageGapScore) ? 'Calculated analysis available for selection' : 'No complete analysis for selection' }}
    </span>
@endsection

@section('content')
    @php
        $overallGap = is_numeric($averageGapScore ?? null)
            ? (float) $averageGapScore
            : null;

        $gapDrivers = [
            [
                'label' => 'Infrastructure Deficit',
                'value' => $infrastructureDeficit,
                'icon' => 'fa-computer',
                'description' => 'Percentage of active applicable ICT units recorded as defective.',
                'formula' => '(Defective Active Applicable Units / Active Applicable Units) x 100',
            ],
            [
                'label' => 'Connectivity Divide',
                'value' => $connectivityDivide,
                'icon' => 'fa-wifi',
                'description' => 'Mean download and upload shortfall against acquired Mbps, available only when every reported connection has both measurements.',
                'formula' => 'Mean across connections of the average of download and upload: [max(Acquired Mbps - Measured Mbps, 0) / Acquired Mbps] x 100',
            ],
            [
                'label' => 'Technological Obsolescence Proxy',
                'value' => $technologicalObsolescence,
                'icon' => 'fa-clock-rotate-left',
                'description' => 'Retired applicable ICT units as a share of total applicable inventory.',
                'formula' => '(Retired Applicable Units / Total Applicable Units) x 100',
            ],
        ];

        $scoreBarClass = fn ($score): string =>
            is_numeric($score) ? 'bg-red-500' : 'bg-gray-300';

        $scoreTextClass = fn ($score): string =>
            is_numeric($score) ? 'text-gray-900' : 'text-gray-500';

        $topBarangays = collect($barangayScores ?? [])
            ->take(5);
        $barangayChartMaximum = max(1, (float) $topBarangays->max('gap_score'));

        $hasFilters =
            request()->filled('q')
            || request()->filled('barangay')
            || request()->filled('type')
            || request()->filled('risk')
            || request('audit_status') === 'approved'
            || request()->filled('date_from')
            || request()->filled('date_to')
            || request('analysis_status', 'not_analyzed') !== 'all';
    @endphp

    <div class="analytics-dashboard min-h-full pb-6">
        <div class="dashboard-content">

            {{-- Finalized city-wide calculation metrics --}}
            <div class="dashboard-summary-grid mb-4">
                @php
                    $cityMetrics = [
                        [
                            'label' => 'Overall ICT Gap',
                            'value' => $overallGap,
                            'icon' => 'fa-chart-line',
                            'formula' => 'Mean institution score across complete assessments only.',
                            'description' => 'Average of complete institution Overall ICT Gap scores. Partial institution scores are shown separately and excluded from this comparison.',
                        ],
                        [
                            'label' => 'Infrastructure Deficit',
                            'value' => $infrastructureDeficit,
                            'icon' => 'fa-building-circle-exclamation',
                            'formula' => '(Defective Active Applicable Units / Active Applicable Units) x 100',
                            'description' => 'Average infrastructure-condition gap from defective active applicable ICT units.',
                        ],
                        [
                            'label' => 'Connectivity Divide',
                            'value' => $connectivityDivide,
                            'icon' => 'fa-wifi',
                            'formula' => 'Mean of [max(Advertised Download Mbps - Measured Download Mbps, 0) / Advertised Download Mbps] x 100 across all reported connections',
                            'description' => 'Average measured Internet-performance shortfall relative to recorded allocation.',
                        ],
                        [
                            'label' => 'Technological Obsolescence Proxy',
                            'value' => $technologicalObsolescence,
                            'icon' => 'fa-clock-rotate-left',
                            'formula' => '(Retired Applicable Units / Total Applicable Units) x 100',
                            'description' => 'Average retirement-based obsolescence proxy for applicable ICT inventory.',
                        ],
                    ];
                @endphp

                @foreach ($cityMetrics as $metric)
                    <x-dashboard-metric :label="$metric['label']" :icon="$metric['icon']" :value="$metric['value']" :formula="$metric['formula']" :description="$metric['description']" />
                @endforeach
            </div>

            {{-- 2 + 3. CAUSE AND LOCATION --}}
            <section class="mb-4 rounded-xl border border-slate-200 bg-slate-50 p-5" aria-label="Overall assessment and priority actions">
                <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700" aria-hidden="true"><i class="fa-solid fa-lightbulb text-lg"></i></span>
                        <h2 class="text-lg font-bold text-slate-900">AI Prescription &amp; Planning Priorities</h2>
                    </div>
                    <span class="inline-flex w-fit items-center rounded-full border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700">
                        {{ $prescription['complete_count'] }} complete · {{ $prescription['partial_count'] ?? 0 }} partial · {{ $prescription['unavailable_count'] ?? 0 }} unavailable
                        <span class="mx-2 text-slate-300">•</span>
                        Mean Gap: {{ $prescription['average_gap'] === null ? 'Not calculated' : number_format($prescription['average_gap'], 1).'%' }}
                    </span>
                </div>

                <div class="mb-4 rounded-lg border border-slate-200 bg-white p-4">
                    <p class="text-[11px] font-bold uppercase tracking-wide text-slate-500">Key Planning Recommendation</p>
                    <p class="mt-2 text-sm leading-6 text-slate-700">{{ $prescription['next_step'] }}</p>
                </div>

                @if (count($prescription['actions']))
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                        @foreach (collect($prescription['actions'])->take(3) as $index => $action)
                            @php
                                $urgency = strtolower((string) ($action['urgency'] ?? 'for review'));
                                $urgencyLabel = strtoupper(str_replace('_', ' ', $urgency));
                                $urgencyClass = match ($urgency) {
                                    'immediate' => 'border-red-200 bg-red-50 text-red-800',
                                    'short_term' => 'border-amber-200 bg-amber-50 text-amber-800',
                                    'medium_term' => 'border-blue-200 bg-blue-50 text-blue-800',
                                    default => 'border-slate-200 bg-slate-100 text-slate-700',
                                };
                                $sourceLabel = ($action['source'] ?? '') === 'AI recommendation' ? 'AI recommendation' : 'Fallback guidance';
                            @endphp
                            <article class="flex min-w-0 flex-col rounded-xl border border-slate-200 bg-white p-4">
                                <div class="mb-3 flex items-center justify-between gap-3">
                                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-red-700 text-sm font-bold text-white">{{ $index + 1 }}</span>
                                    <span class="rounded-full border px-2.5 py-1 text-[10px] font-bold tracking-wide {{ $urgencyClass }}">{{ $urgencyLabel }}</span>
                                </div>
                                <h3 class="text-sm font-bold leading-5 text-slate-900">{{ $action['action'] }}</h3>
                                <p class="mt-2 text-xs text-slate-600">{{ $action['institution'] ?? 'Institution unavailable' }}</p>
                                <span class="mt-3 inline-flex w-fit items-center rounded-full bg-slate-100 px-2.5 py-1 text-[10px] font-semibold text-slate-600">{{ $sourceLabel }}</span>
                            </article>
                        @endforeach
                    </div>
                @else
                    <div class="rounded-lg border border-slate-200 bg-white px-4 py-5 text-sm text-slate-600">No stored priority actions are available for this selection. Complete and validate records, then run institution analytics.</div>
                @endif

                <div class="mt-4 flex items-start gap-2 border-t border-slate-200 pt-3 text-xs leading-5 text-slate-500">
                    <i class="fa-solid fa-circle-info mt-0.5 shrink-0" aria-hidden="true"></i>
                    <p>Overall assessment uses the selected calculated results. Priority actions come from stored institution recommendations, ordered by overall ICT gap; source labels identify AI recommendations and fallback guidance.</p>
                </div>
            </section>
            <div class="analytics-chart-grid">
                {{-- Gap Drivers --}}
                <section class="dashboard-card p-4">
                    <div class="mb-5 flex items-start justify-between gap-4">
                        <div>

                            <h2 class="mt-1 text-base font-semibold text-gray-900">
                                City-wide Gap Drivers
                            </h2>
                        </div>

                        @if ($primaryCityConcern)
                            <div class="max-w-52 rounded-lg border border-red-100 bg-red-50 px-3 py-2 text-right">
                                <p class="text-[10px] font-semibold uppercase tracking-wider text-red-500">
                                    Primary Concern
                                </p>

                                <p class="mt-0.5 text-xs font-semibold text-red-800">
                                    {{ $primaryCityConcern['label'] }}
                                </p>
                            </div>
                        @endif
                    </div>

                    <div class="space-y-4">
                        @foreach ($gapDrivers as $driver)
                            @php
                                $driverValue = is_numeric($driver['value'])
                                    ? min(100, max(0, (float) $driver['value']))
                                    : null;
                            @endphp

                            <div class="group cursor-help">
                                <div class="mb-2 flex items-center justify-between gap-4">
                                    <div class="flex min-w-0 items-center gap-3">
                                        <span
                                            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-gray-600 transition group-hover:bg-red-50 group-hover:text-red-600">
                                            <i class="fa-solid {{ $driver['icon'] }}"></i>
                                        </span>

                                        <div class="min-w-0">
                                            <div class="flex items-center gap-1.5">
                                                <p class="text-sm font-semibold text-gray-800 transition group-hover:text-red-700">
                                                    {{ $driver['label'] }}
                                                </p>
                                                <x-metric-info
                                                    :title="$driver['label']"
                                                    :formula="$driver['formula']"
                                                    :description="$driver['description']" />
                                            </div>

                                            <p class="text-xs text-gray-500" title="{{ $driver['description'] }}">
                                                {{ $driver['description'] }}
                                            </p>
                                        </div>
                                    </div>

                                    <span class="shrink-0 text-sm font-bold {{ $scoreTextClass($driverValue) }}">
                                        {{ $driverValue !== null ? number_format($driverValue, 1) . '%' : 'No data' }}
                                    </span>
                                </div>

                                <div class="h-2 overflow-hidden rounded-full bg-gray-100 transition group-hover:shadow-inner">
                                    <div class="h-full rounded-full transition-all duration-500 driver-color-{{ $loop->index }}"
                                        style="width: {{ $driverValue ?? 0 }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    @if ($primaryCityConcern)
                        <div class="mt-5 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                            <p class="text-xs leading-5 text-gray-600">
                                <strong class="font-semibold text-gray-900">
                                    Planning focus:
                                </strong>
                                {{ $primaryCityConcern['label'] }} currently has the highest average deficit at
                                <strong class="font-semibold text-gray-900">
                                    {{ number_format((float) $primaryCityConcern['score'], 1) }}%
                                </strong>
                                among the three research dimensions.
                            </p>
                        </div>
                    @endif
                </section>

                {{-- Priority Barangays --}}
                <section class="dashboard-card p-4">
                    <div class="mb-5 flex items-start justify-between gap-4">
                        <div>

                            <h2 class="mt-1 text-base font-semibold text-gray-900">
                                Priority Barangays
                            </h2>
                        </div>

                        <span class="rounded-lg border border-gray-200 bg-gray-50 px-2.5 py-1 text-[11px] font-semibold text-gray-500">
                            Top 5
                        </span>
                    </div>

                    @if ($topBarangays->isEmpty())
                        <div class="flex min-h-56 flex-col items-center justify-center text-center">
                            <span class="flex h-12 w-12 items-center justify-center rounded-full bg-gray-100 text-gray-400">
                                <i class="fa-solid fa-map-location-dot text-lg"></i>
                            </span>

                            <p class="mt-3 text-sm font-semibold text-gray-700">
                                No barangay gap summary available
                            </p>

                            <p class="mt-1 max-w-sm text-xs leading-5 text-gray-500">
                                Barangay summaries will appear after institutions have complete ICT gap assessments.
                            </p>
                        </div>
                    @else
                        <div class="barangay-chart" role="group" aria-label="Top five mean available institution ICT Gap scores by barangay">
                            @foreach ($topBarangays as $index => $barangay)
                                @php
                                    $barHeight = min(100, max(0, $barangay['gap_score'])) / $barangayChartMaximum * 100;
                                @endphp
                                <a class="barangay-chart-column" href="{{ route('analytics', array_merge(request()->except('page'), ['barangay' => $barangay['id']])) }}"
                                    title="{{ $barangay['name'] }}: {{ number_format($barangay['gap_score'], 1) }}% mean ICT gap; {{ $barangay['institution_count'] }} analyzed institutions">
                                    <div class="barangay-chart-track"><strong style="bottom: calc({{ $barHeight }}% + 0.375rem)">{{ number_format($barangay['gap_score'], 1) }}%</strong><span class="analysis-barangay-bar" style="height: {{ $barHeight }}%"></span></div>
                                    <span>{{ $barangay['name'] }}</span>
                                </a>
                            @endforeach
                        </div>
                        <p class="mt-3 text-xs text-gray-500">Means use available institution scores in this selection, not complete barangay-wide assessments. Bar heights are relative to the highest displayed mean; color does not indicate severity.</p>

                        @if ($topBarangays->count() >= 5)
                            <div class="mt-4 text-center">
                                <a href="{{ route('map') }}"
                                    class="inline-flex items-center gap-1.5 text-xs font-semibold text-red-600 hover:text-red-700 transition">
                                    <span>View All Barangays on Map</span>
                                    <i class="fa-solid fa-arrow-right text-[10px]"></i>
                                </a>
                            </div>
                        @endif
                    @endif
                </section>
            </div>

            {{-- 4. INSTITUTION ACTION LIST --}}
            @unless(auth()->user()->isViewer())
            <section id="institution-list" class="dashboard-card institution-priority-table overflow-hidden" aria-busy="false">
                <div class="border-b border-slate-200 bg-slate-50 p-4">
                    <div class="flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">
                        <div class="flex items-baseline gap-2">
                            <h2 class="shrink-0 whitespace-nowrap text-lg font-bold text-slate-900">Priority List</h2>
                            <span data-priority-result-count class="text-xs font-medium text-slate-500">{{ number_format($filteredInstitutionCount ?? 0) }} institutions</span>
                        </div>
                        <form method="GET" action="{{ url()->current() }}" data-priority-filters class="flex min-w-0 flex-wrap items-center gap-2 xl:justify-end">
                            <label for="priorityInstitutionSearch" class="sr-only">Search institution</label>
                            <div class="relative w-full sm:w-44 xl:w-48">
                                <i class="fa-solid fa-magnifying-glass pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-xs text-slate-400" aria-hidden="true"></i>
                                <input id="priorityInstitutionSearch" type="search" aria-label="Search institution" name="q" value="{{ request('q') }}" placeholder="Search institution" class="w-full rounded-lg border border-slate-300 bg-white py-2 pl-9 pr-3 text-sm text-slate-700 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                            </div>
                            <label class="sr-only" for="priorityBarangayFilter">Filter by barangay</label>
                            <select id="priorityBarangayFilter" name="barangay" class="min-w-[130px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                                <option value="">All Barangays</option>
                                @foreach ($barangays ?? [] as $barangay)
                                    <option value="{{ $barangay->id }}" @selected((string) request('barangay') === (string) $barangay->id)>{{ $barangay->name }}</option>
                                @endforeach
                            </select>
                            <label class="sr-only" for="priorityTypeFilter">Filter by institution type</label>
                            <select id="priorityTypeFilter" name="type" class="min-w-[105px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                                <option value="">All Types</option>
                                <option value="School" @selected(request('type') === 'School')>School</option>
                                <option value="Barangay Hall" @selected(request('type') === 'Barangay Hall')>Barangay Hall</option>
                            </select>
                            <label class="sr-only" for="priorityAnalysisStatusFilter">Filter by analysis status</label>
                            <select id="priorityAnalysisStatusFilter" name="analysis_status" class="min-w-[160px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                                <option value="not_analyzed" @selected(request('analysis_status', 'not_analyzed') === 'not_analyzed')>Not Analyzed</option>
                                <option value="analyzed" @selected(request('analysis_status') === 'analyzed')>Analyzed</option>
                                <option value="all" @selected(request('analysis_status') === 'all')>All Institutions</option>
                            </select>
                            <label class="sr-only" for="priorityRiskFilter">Filter by assessment status</label>
                            <select id="priorityRiskFilter" name="risk" class="min-w-[195px] rounded-lg border border-slate-300 bg-white py-2 pl-3 pr-8 text-sm text-slate-700 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                                <option value="">All Assessment Statuses</option>
                                <option value="assessed" @selected(request('risk') === 'assessed')>Assessed</option>
                                <option value="insufficient_data" @selected(request('risk') === 'insufficient_data')>Insufficient Data</option>
                            </select>
                            <label class="sr-only" for="priorityAuditFilter">Filter by audit status</label>
                            <select id="priorityAuditFilter" name="audit_status" class="min-w-[140px] rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                                <option value="all" @selected(request('audit_status', 'all') !== 'approved')>All Audit Records</option>
                                <option value="approved" @selected(request('audit_status') === 'approved')>Approved Only</option>
                            </select>
                            <button type="button" data-priority-reset class="inline-flex shrink-0 items-center justify-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-red-200">
                                <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Reset
                            </button>
                            <span data-priority-filter-status class="sr-only" role="status" aria-live="polite"></span>
                        </form>
                    </div>
                </div>

                <div class="analytics-table-scroll overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th scope="col" class="px-3 py-3 text-left text-xs text-gray-500">#</th>
                                <th class="group px-5 py-3 text-left">
                                    <a href="{{ url()->current() }}?{{ http_build_query(array_merge(request()->except('sort', 'order', 'page'), ['sort' => 'name', 'order' => request('sort') === 'name' && request('order') === 'asc' ? 'desc' : 'asc'])) }}"
                                        class="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-gray-500 transition hover:text-gray-700">
                                        Institution
                                        @if(request('sort') === 'name')
                                            <i class="fa-solid fa-sort-{{ request('order') === 'desc' ? 'down' : 'up' }} text-[10px]"></i>
                                        @else
                                            <i class="fa-solid fa-sort text-[10px] opacity-0 group-hover:opacity-50"></i>
                                        @endif
                                    </a>
                                </th>

                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                                    Barangay
                                </th>

                                <th class="group px-4 py-3 text-left">
                                    <a href="{{ url()->current() }}?{{ http_build_query(array_merge(request()->except('sort', 'order', 'page'), ['sort' => 'gap_score', 'order' => request('sort') === 'gap_score' && request('order') === 'desc' ? 'asc' : 'desc'])) }}"
                                        class="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-gray-500 transition hover:text-gray-700">
                                        Overall ICT Gap
                                        @if(request('sort') === 'gap_score' || !request('sort'))
                                            <i class="fa-solid fa-sort-{{ request('order') === 'asc' ? 'up' : 'down' }} text-[10px]"></i>
                                        @else
                                            <i class="fa-solid fa-sort text-[10px] opacity-0 group-hover:opacity-50"></i>
                                        @endif
                                    </a>
                                </th>

                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                                    Main Concern
                                </th>

                                <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                                    Recommended First Action
                                </th>
                            </tr>
                        </thead>

                        <tbody class="divide-y divide-gray-100 bg-white">
                            @forelse ($analytics ?? [] as $analytic)
                                @php
                                    $institution = $analytic->institution;

                                    $gapScore = is_numeric($analytic->gap_score)
                                        ? (float) $analytic->gap_score
                                        : null;

                                    $riskLevel = strtolower(
                                        (string) ($analytic->risk_level ?? 'insufficient_data')
                                    );

                                    $isUsableAnalysis = $analytic->exists
                                        && $analytic->processing_status === 'completed'
                                        && $analytic->analysis_date !== null
                                        && is_numeric($analytic->gap_score)
                                        && (float) $analytic->gap_score >= 0
                                        && (float) $analytic->gap_score <= 100
                                        && $riskLevel === 'assessed';

                                    $recommendationDetails = $analytic->recommendations_detail;

                                    if (is_string($recommendationDetails)) {
                                        $recommendationDetails = json_decode(
                                            $recommendationDetails,
                                            true
                                        );
                                    }

                                    if (!is_array($recommendationDetails)) {
                                        $recommendationDetails = [];
                                    }

                                    $resultCompleteness = data_get($recommendationDetails, 'assessment.result_completeness')
                                        ?? ($isUsableAnalysis ? 'complete' : ($analytic->gap_score !== null ? 'partial' : 'unavailable'));
                                    $riskLabel = $analytic->processing_status === 'failed'
                                        ? 'Calculation Failed'
                                        : ($resultCompleteness === 'complete' ? 'Complete' : ($resultCompleteness === 'partial' ? 'Partial' : (! $analytic->exists ? 'Not Analyzed' : 'Unavailable')));
                                    $riskBadge = $resultCompleteness === 'complete'
                                        ? 'bg-blue-100 text-blue-700'
                                        : ($resultCompleteness === 'partial' ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-gray-700');

                                    $rowPriorities = $recommendationDetails['priorities'] ?? [];

                                    if (!is_array($rowPriorities)) {
                                        $rowPriorities = [];
                                    }

                                    $firstPriority = $rowPriorities[0] ?? null;

                                    $firstAction = is_array($firstPriority)
                                        ? ($firstPriority['priority'] ?? null)
                                        : (is_string($firstPriority) ? $firstPriority : null);

                                    $firstAction = $firstAction
                                        ?: $analytic->policy_recommendation;

                                    $urgency = is_array($firstPriority)
                                        ? ($firstPriority['urgency'] ?? null)
                                        : null;

                                    $urgencyLabel = $urgency
                                        ? str_replace('_', ' ', $urgency)
                                        : null;

                                    $urgencyClasses = match ($urgency) {
                                        'immediate' => 'border-red-200 bg-red-50 text-red-700',
                                        'short_term' => 'border-orange-200 bg-orange-50 text-orange-700',
                                        'medium_term' => 'border-blue-200 bg-blue-50 text-blue-700',
                                        default => 'border-gray-200 bg-gray-50 text-gray-600',
                                    };

                                    $rowDimensions = collect([
                                        [
                                            'label' => 'Infrastructure Deficit',
                                            'score' => $analytic->infrastructure_deficit_score,
                                            'formula' => '(Defective Active Applicable Units / Active Applicable Units) x 100',
                                            'description' => 'Percentage of active applicable ICT units recorded as defective.',
                                        ],
                                        [
                                            'label' => 'Connectivity Divide',
                                            'score' => $analytic->connectivity_divide_score,
                                            'formula' => 'Mean across connections of average download and upload shortfall: [max(Acquired Mbps - Measured Mbps, 0) / Acquired Mbps] x 100',
                                            'description' => 'Relative download and upload shortfall against acquired Mbps.',
                                        ],
                                        [
                                            'label' => 'Technological Obsolescence Proxy',
                                            'score' => $analytic->technological_obsolescence_score,
                                            'formula' => '(Retired Applicable Units / Total Applicable Units) x 100',
                                            'description' => 'Retirement-based proxy for applicable ICT inventory.',
                                        ],
                                    ])
                                        ->filter(fn ($item) => is_numeric($item['score']))
                                        ->sortByDesc(fn ($item) => (float) $item['score'])
                                        ->values();

                                    $mainConcern = $rowDimensions->first();
                                @endphp

                                <tr class="align-top transition hover:bg-gray-50">
                                    <td class="px-3 py-4 text-xs text-gray-500">
                                        <div class="flex items-center gap-1">
                                            <button type="button" data-analysis-row-toggle aria-expanded="false"
                                                aria-controls="analysis-details-{{ $analytic->id }}"
                                                aria-label="Assessment details for {{ $institution?->name ?? 'unavailable institution' }}"
                                                class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded text-gray-600 hover:bg-gray-100">
                                                <i class="fa-solid fa-chevron-right text-xs" aria-hidden="true"></i>
                                            </button>
                                            {{ ($analytics->firstItem() ?? 1) + $loop->index }}
                                        </div>
                                    </td>
                                    <td class="px-5 py-4">
                                        @if ($institution)
                                            <a href="{{ route('institutions.show', $institution) }}"
                                                class="group block">
                                                <p
                                                    class="max-w-64 text-sm font-semibold text-gray-900 transition group-hover:text-red-700">
                                                    {{ $institution->name }}
                                                </p>

                                                <p class="mt-1 text-xs text-gray-500">
                                                    {{ $institution->type ?? 'Type not specified' }}
                                                </p>
                                                <p class="mt-1 text-[11px] text-gray-500">
                                                    Latest audit: {{ $institution->latestAudit ? ucfirst(str_replace('_', ' ', $institution->latestAudit->validation_status)) : 'No audit submitted' }}
                                                </p>
                                            </a>
                                        @else
                                            <span class="text-sm text-gray-400">
                                                Institution unavailable
                                            </span>
                                        @endif
                                    </td>

                                    <td class="px-4 py-4">
                                        @if($institution?->barangay)
                                            <a href="{{ route('analytics', array_merge(request()->except('page'), ['barangay' => $institution->barangay->id])) }}"
                                                class="text-sm font-medium text-gray-600 transition hover:text-red-600 hover:underline"
                                                title="Filter by {{ $institution->barangay->name }}">
                                                {{ $institution->barangay->name }}
                                            </a>
                                        @else
                                            <span class="text-sm text-gray-400">Not assigned</span>
                                        @endif
                                    </td>

                                    <td class="px-4 py-4">
                                        <div class="flex flex-col items-start gap-1.5">
                                            <span class="text-sm font-bold {{ $scoreTextClass($gapScore) }}">
                                                {{ $gapScore !== null ? number_format($gapScore, 1) . '%' : '—' }}
                                            </span>
                                            @if ($resultCompleteness === 'partial')
                                                <span class="text-[10px] text-amber-700">{{ data_get($recommendationDetails, 'assessment.metric_coverage', 'Partial metrics') }}</span>
                                            @endif

                                            <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold {{ $riskBadge }}">
                                                {{ $riskLabel }}
                                            </span>
                                        </div>
                                    </td>

                                    <td class="px-4 py-4">
                                        @if ($mainConcern)
                                            <div class="flex items-center gap-1.5">
                                                <p class="text-sm font-semibold text-gray-800">
                                                    {{ $mainConcern['label'] }}
                                                </p>
                                                <x-metric-info
                                                    :title="$mainConcern['label']"
                                                    :formula="$mainConcern['formula']"
                                                    :description="$mainConcern['description']" />
                                            </div>

                                            <p class="mt-1 text-xs text-gray-500">
                                                {{ number_format((float) $mainConcern['score'], 1) }}% deficit
                                            </p>
                                        @else
                                            <span class="text-sm text-gray-400">
                                                Not available
                                            </span>
                                        @endif
                                    </td>

                                    <td class="px-5 py-4">
                                        @if ($firstAction)
                                            <div class="max-w-xl">
                                                <p class="text-sm font-semibold leading-relaxed {{ match($urgency) {
                                                    'immediate' => 'text-red-700',
                                                    'short_term' => 'text-orange-700',
                                                    'medium_term' => 'text-blue-700',
                                                    default => 'text-gray-800',
                                                } }}" title="{{ $firstAction }}">
                                                    {{ Str::limit($firstAction, 90) }}
                                                </p>
                                            </div>
                                        @else
                                            <span class="text-sm italic text-gray-400">
                                                No recommendation available.
                                            </span>
                                        @endif
                                    </td>
                                </tr>
                                <tr id="analysis-details-{{ $analytic->id }}" class="analysis-priority-details" hidden>
                                    <td colspan="6">
                                        @include('analytics._priority-details')
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-5 py-14 text-center">
                                        <span
                                            class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-gray-100 text-gray-400">
                                            <i class="fa-solid fa-chart-column"></i>
                                        </span>

                                        <p class="mt-3 text-sm font-semibold text-gray-700">
                                            {{ $hasFilters ? 'No institutions match the selected filters.' : 'No analytics records available.' }}
                                        </p>

                                        <p class="mt-1 text-xs text-gray-500">
                                            {{ $hasFilters
                                                ? 'Clear or change the filters to review other institutions.'
                                                : 'Run institution analytics to generate decision-support results.' }}
                                        </p>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if (method_exists($analytics, 'links'))
                    <div class="border-t border-gray-200">
                        <div class="flex flex-col gap-4 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                            <div class="text-sm text-gray-600">
                                Showing
                                <span class="font-semibold text-gray-900">{{ $analytics->firstItem() ?? 0 }}</span>
                                to
                                <span class="font-semibold text-gray-900">{{ $analytics->lastItem() ?? 0 }}</span>
                                of
                                <span class="font-semibold text-gray-900">{{ $analytics->total() }}</span>
                                institutions
                            </div>

                            {{ $analytics->links() }}
                        </div>
                    </div>
                @endif
            </section>
            @endunless

        </div>
    </div>
@endsection
