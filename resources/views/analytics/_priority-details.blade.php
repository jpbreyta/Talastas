@php
    $connectionAssessment = data_get($recommendationDetails, 'connectivity_assessment');
    $connections = collect(data_get($connectionAssessment, 'connections', []));
    $reportedConnections = data_get($connectionAssessment, 'reported_connection_count');
    $scoredConnections = data_get($connectionAssessment, 'valid_connection_count');
    $planCounts = data_get($connectionAssessment, 'plan_counts', []);
    $assessmentDate = $analytic->analysis_date?->format('M d, Y g:i A') ?? 'Not recorded';
    $priorityRationale = is_array($firstPriority) ? ($firstPriority['rationale'] ?? null) : null;
    $policyText = trim((string) ($analytic->policy_recommendation ?? ''));
@endphp

<div class="border-y border-slate-200 bg-slate-50/90 px-4 py-5 sm:px-6">
    <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
        <section class="min-w-0 rounded-xl border border-slate-200 bg-white p-4 shadow-sm lg:col-span-5" aria-label="Connectivity assessment">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-base font-bold text-slate-900">Connectivity assessment</h3>
                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-semibold text-slate-600">
                    {{ $scoredConnections ?? 0 }} of {{ $reportedConnections ?? 0 }} connections scored
                </span>
            </div>

            @if (is_array($connectionAssessment) && ($connectionAssessment['status'] ?? '') === 'no_service')
                <p class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">No Internet service is recorded.</p>
            @endif

            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                @foreach ([
                    'identifiable' => 'Identifiable plans',
                    'price_only' => 'Price-only plans',
                    'ambiguous' => 'Ambiguous plans',
                    'not_recorded' => 'Unrecorded plans',
                ] as $field => $label)
                    <div class="rounded-lg bg-slate-50 p-2.5 text-center">
                        <p class="text-[10px] leading-4 text-slate-500">{{ $label }}</p>
                        <p class="mt-0.5 text-base font-bold tabular-nums text-slate-900">{{ data_get($planCounts, $field, 0) }}</p>
                    </div>
                @endforeach
            </div>

            @forelse ($connections as $index => $connection)
                @php
                    $shortfall = $connection['shortfall_percent'] ?? null;
                    $shortfallClass = !is_numeric($shortfall)
                        ? 'bg-slate-100 text-slate-600'
                        : ((float) $shortfall >= 75 ? 'bg-red-100 text-red-800' : ((float) $shortfall > 0 ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800'));
                    $connectionNumber = $connection['connection_number'] ?? ($index + 1);
                @endphp
                <article class="mt-2.5 rounded-lg border border-slate-200 p-3">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <h4 class="text-sm font-semibold text-slate-900">Connection {{ $connectionNumber }}</h4>
                        <span class="rounded-full px-2.5 py-1 text-[10px] font-bold {{ $shortfallClass }}">
                            {{ is_numeric($shortfall) ? number_format((float) $shortfall, 2).'%' : 'Not calculated' }} Shortfall
                        </span>
                    </div>
                    <dl class="grid grid-cols-1 gap-x-3 gap-y-2 text-xs sm:grid-cols-3">
                        @foreach ([
                            'advertised_download_mbps' => 'Acquired Mbps',
                            'download_speed_mbps' => 'Measured Download',
                            'upload_speed_mbps' => 'Measured Upload',
                        ] as $field => $label)
                            <div class="min-w-0">
                                <dt class="text-[10px] leading-4 text-slate-500">{{ $label }}</dt>
                                <dd class="font-semibold tabular-nums text-slate-800">{{ isset($connection[$field]) && is_numeric($connection[$field]) ? number_format((float) $connection[$field], 2).' Mbps' : 'Not recorded' }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </article>
            @empty
                <p class="mt-3 rounded-lg border border-dashed border-slate-300 px-3 py-4 text-xs text-slate-500">Connection-level measurements are not recorded for this assessment.</p>
            @endforelse

            @if ($institution)
                <a href="{{ route('institutions.show', ['institution' => $institution->id, 'tab' => 'connectivity']) }}#institutionInventory" class="mt-3 inline-flex items-center gap-2 text-sm font-semibold text-red-700 hover:text-red-800 hover:underline">
                    View Internet Connectivity <i class="fa-solid fa-arrow-right text-xs" aria-hidden="true"></i>
                </a>
            @endif
        </section>

        <section class="flex min-w-0 flex-col justify-between rounded-xl border border-slate-200 bg-white p-4 shadow-sm lg:col-span-7" aria-label="Assessment context and recommendations">
            <div>
                <h3 class="text-base font-bold text-slate-900">Assessment context &amp; recommendations</h3>
                <div class="mt-3 flex flex-wrap gap-2">
                    <span class="inline-flex rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-medium text-slate-700">Coverage: Hardware, Software &amp; Network</span>
                    <span class="inline-flex rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-medium text-slate-700">Assessed: {{ $assessmentDate }}</span>
                </div>

                <div class="mt-4">
                    <h4 class="text-sm font-semibold text-slate-800">Diagnostic Narrative</h4>
                    @if (filled($analytic->infrastructure_narrative))
                        <p class="mt-1.5 whitespace-pre-line text-sm leading-relaxed text-slate-700">{{ $analytic->infrastructure_narrative }}</p>
                    @else
                        <p class="mt-1.5 text-sm leading-relaxed text-slate-500">No diagnostic narrative is available for this assessment.</p>
                    @endif
                </div>

                @if ($firstAction || filled($priorityRationale) || ($policyText !== '' && $policyText !== $firstAction))
                    <div class="mt-3 rounded-lg border border-red-200/80 bg-red-50/50 p-3.5">
                        <h4 class="text-sm font-bold text-red-900">{{ $firstAction ?: 'Recommended corrective action' }}</h4>
                        <ul class="mt-2 space-y-2 text-sm leading-relaxed text-slate-700">
                            @if (filled($priorityRationale))
                                <li class="flex items-start gap-2"><i class="fa-solid fa-check mt-1 text-xs text-red-700" aria-hidden="true"></i><span>{{ $priorityRationale }}</span></li>
                            @endif
                            @if ($policyText !== '' && $policyText !== $firstAction && $policyText !== $priorityRationale)
                                <li class="flex items-start gap-2"><i class="fa-solid fa-arrow-right mt-1 text-xs text-red-700" aria-hidden="true"></i><span>{{ $policyText }}</span></li>
                            @endif
                        </ul>
                    </div>
                @endif
            </div>

            @if ($institution)
                <a href="{{ route('institutions.show', $institution) }}" class="mt-4 inline-flex items-center gap-2 border-t border-slate-100 pt-3 text-sm font-semibold text-red-700 hover:text-red-800 hover:underline">
                    Open Institution Details <i class="fa-solid fa-arrow-right text-xs" aria-hidden="true"></i>
                </a>
            @endif
        </section>
    </div>
</div>
