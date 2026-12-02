@extends('layouts.app')

@section('page-title', 'ICT Audits & Data Integrity')
@section('page-icon', 'fa-clipboard-check')

@section('dashboard-layout', 'enabled')

@section('page-tools')
@endsection

@section('content')
@php
    $statuses = [
        'pending' => 'Pending',
        'revision_required' => 'Revision Required',
        'flagged' => 'Flagged',
        'validated' => 'Validated',
        'approved' => 'Approved',
    ];
    $selectedStatus = request('status');
    $statusTabs = [
        '' => 'All',
        'pending' => 'Pending',
        'revision_required' => 'Revision Required',
        'flagged' => 'Flagged',
        'validated' => 'Validated',
        'approved' => 'Approved',
    ];
    $statusClass = fn (string $status): string => match ($status) {
        'pending' => 'bg-amber-100 text-amber-800',
        'revision_required' => 'bg-orange-100 text-orange-800',
        'flagged' => 'bg-red-100 text-red-800',
        'validated', 'approved' => 'bg-emerald-100 text-emerald-800',
        default => 'bg-slate-100 text-slate-700',
    };
@endphp

<div class="flex min-h-0 min-w-0 flex-1 flex-col overflow-y-auto bg-slate-100/80">
    <div class="mx-auto w-full max-w-[1500px] space-y-4 px-4 py-6 sm:px-6 lg:px-8">
        @if (session('success'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800" role="status">
                <i class="fa-solid fa-circle-check mr-2" aria-hidden="true"></i>{{ session('success') }}
            </div>
        @endif
        <header class="flex items-center gap-4 rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
            <span class="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-amber-50 text-amber-800">
                <i class="fa-solid fa-shield-halved text-2xl" aria-hidden="true"></i>
            </span>
            <div>
                <h1 class="text-xl font-bold tracking-tight text-slate-900">ICT Audits &amp; Data Integrity</h1>
                <p class="mt-1 text-sm text-slate-600">Review quarterly submissions, verify institution inventory records, and approve audits for citywide gap analysis.</p>
            </div>
        </header>

        <section class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Audit summary">
            @foreach ([
                ['label' => 'Total Submissions', 'value' => $totalSubmissions, 'icon' => 'fa-boxes-stacked', 'tone' => 'bg-slate-100 text-slate-700', 'number' => 'text-slate-900'],
                ['label' => 'Pending Review', 'value' => $pendingCount, 'icon' => 'fa-inbox', 'tone' => 'bg-amber-100 text-amber-700', 'number' => 'text-amber-800'],
                ['label' => 'Approved & Verified', 'value' => $verifiedCount, 'icon' => 'fa-circle-check', 'tone' => 'bg-emerald-100 text-emerald-700', 'number' => 'text-emerald-800'],
                ['label' => 'Revision / Flagged', 'value' => $attentionCount, 'icon' => 'fa-triangle-exclamation', 'tone' => 'bg-red-100 text-red-700', 'number' => 'text-red-800'],
            ] as $metric)
                <article class="flex min-h-[92px] items-center gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
                    <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl {{ $metric['tone'] }}"><i class="fa-solid {{ $metric['icon'] }} text-lg" aria-hidden="true"></i></span>
                    <div>
                        <p class="text-xs font-medium text-slate-500">{{ $metric['label'] }}</p>
                        <p class="mt-0.5 text-2xl font-bold leading-none tabular-nums {{ $metric['number'] }}">{{ number_format($metric['value']) }}</p>
                    </div>
                </article>
            @endforeach
        </section>

        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-col gap-3 border-b border-slate-200 p-4 xl:flex-row xl:items-center xl:justify-between">
                <nav class="flex flex-wrap items-center gap-2" aria-label="Filter audits by status">
                    @foreach ($statusTabs as $key => $label)
                        @php
                            $tabCount = $key === '' ? $totalSubmissions : $statusCounts[$key];
                            $active = (string) $selectedStatus === (string) $key;
                        @endphp
                        <a href="{{ route('audits.index', array_filter(['q' => request('q'), 'status' => $key !== '' ? $key : null])) }}"
                            @if ($active) aria-current="page" @endif
                            class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition {{ $active ? 'border-red-900 bg-red-950 text-white' : 'border-slate-300 bg-slate-100 text-slate-800 hover:bg-slate-200' }}">
                            {{ $label }} <span class="{{ $active ? 'text-red-100' : 'text-slate-500' }}">({{ number_format($tabCount) }})</span>
                        </a>
                    @endforeach
                </nav>
                <form method="GET" action="{{ route('audits.index') }}" class="flex w-full items-center gap-2 xl:max-w-sm">
                    @if ($selectedStatus)
                        <input type="hidden" name="status" value="{{ $selectedStatus }}">
                    @endif
                    <label for="auditSearch" class="sr-only">Search institution or barangay</label>
                    <div class="relative min-w-0 flex-1">
                        <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-400" aria-hidden="true"></i>
                        <input id="auditSearch" type="search" name="q" value="{{ request('q') }}" placeholder="Search institution or barangay..." class="w-full rounded-lg border border-slate-300 bg-white py-2 pl-9 pr-3 text-sm text-slate-800 placeholder:text-slate-400 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                    </div>
                    <button type="submit" class="rounded-lg bg-slate-900 px-3.5 py-2 text-sm font-semibold text-white hover:bg-slate-800">Search</button>
                </form>
            </div>

            <div class="w-full overflow-x-auto">
                <table class="min-w-[1120px] w-full table-auto">
                    <thead class="bg-slate-50 text-left">
                        <tr>
                            <th class="px-4 py-3 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Institution &amp; Barangay</th>
                            <th class="px-4 py-3 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Submitted By</th>
                            <th class="px-4 py-3 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Audit Date</th>
                            <th class="px-4 py-3 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Inventory Snapshot</th>
                            <th class="px-4 py-3 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Validation Status</th>
                            <th class="px-4 py-3 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Notes</th>
                            <th class="px-4 py-3 text-right text-[11px] font-semibold uppercase tracking-wide text-slate-500">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($audits as $audit)
                            @php
                                $inventory = $audit->institution?->ictInventory ?? collect();
                                $recorded = \App\Services\InventoryCounts::sum($inventory, 'total_count');
                                $activeUnits = \App\Services\InventoryCounts::sum($inventory, 'active_count');
                                $defective = \App\Services\InventoryCounts::sum($inventory, 'defective_count');
                                $hasMeasuredConnectivity = $audit->institution?->has_internet_connection === true && (
                                    ($audit->institution?->download_speed_mbps !== null && $audit->institution?->upload_speed_mbps !== null)
                                    || $audit->institution?->internetConnections?->contains(fn ($connection) => $connection->download_speed_mbps !== null && $connection->upload_speed_mbps !== null)
                                );
                            @endphp
                            <tr class="align-middle hover:bg-slate-50/80">
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-2.5">
                                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-600"><i class="fa-solid fa-building text-sm" aria-hidden="true"></i></span>
                                        <div class="min-w-0">
                                            <a href="{{ route('institutions.show', $audit->institution_id) }}" class="block max-w-[260px] truncate text-sm font-semibold text-slate-900 hover:text-red-700">{{ $audit->institution?->name ?? 'Institution unavailable' }}</a>
                                            <p class="mt-0.5 text-xs text-slate-500">{{ $audit->institution?->barangay?->name ?? 'Barangay not recorded' }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-sm text-slate-700">{{ $audit->auditor?->name ?? 'Unknown' }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-sm text-slate-700">{{ $audit->audit_date?->format('M d, Y') ?? '—' }}</td>
                                <td class="px-4 py-3">
                                    <p class="whitespace-nowrap text-sm font-semibold text-slate-800">{{ $recorded === null ? '—' : number_format($recorded) }} Units <span class="font-normal text-slate-400">•</span> {{ $activeUnits === null ? '—' : number_format($activeUnits) }} Active</p>
                                    <p class="mt-0.5 text-[11px] text-slate-500">{{ $defective === null ? '—' : number_format($defective) }} Defective</p>
                                </td>
                                <td class="px-4 py-3"><span class="inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold {{ $statusClass($audit->validation_status) }}">{{ $statuses[$audit->validation_status] ?? $audit->validation_status }}</span></td>
                                <td class="max-w-[190px] px-4 py-3 text-xs leading-5 text-slate-600"><span class="line-clamp-2">{{ \Illuminate\Support\Str::limit($audit->notes ?: '—', 100) }}</span></td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <button type="button" data-review-audit
                                            data-audit-id="{{ $audit->audit_id }}"
                                            data-institution-name="{{ $audit->institution?->name ?? 'Institution unavailable' }}"
                                            data-barangay-name="{{ $audit->institution?->barangay?->name ?? 'Barangay not recorded' }}"
                                            data-submitter-name="{{ $audit->auditor?->name ?? 'Unknown' }}"
                                            data-audit-date="{{ $audit->audit_date?->toDateString() }}"
                                            data-formatted-audit-date="{{ $audit->audit_date?->format('M d, Y') ?? '—' }}"
                                            data-validation-status="{{ $audit->validation_status }}"
                                            data-notes="{{ $audit->notes ?? '' }}"
                                            data-recorded-units="{{ $recorded === null ? '—' : number_format($recorded) }}"
                                            data-active-units="{{ $activeUnits === null ? '—' : number_format($activeUnits) }}"
                                            data-defective-units="{{ $defective === null ? '—' : number_format($defective) }}"
                                            data-connectivity-status="{{ $hasMeasuredConnectivity ? 'Recorded' : 'Incomplete' }}"
                                            data-update-url="{{ route('audits.update', $audit) }}"
                                            data-delete-url="{{ route('audits.destroy', $audit) }}"
                                            class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-800 hover:border-red-300 hover:bg-red-50 hover:text-red-700"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i>Review</button>
                                        <a href="{{ route('institutions.show', $audit->institution_id) }}" class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-slate-300 bg-white text-slate-600 hover:bg-slate-100" title="View institution" aria-label="View institution"><i class="fa-solid fa-eye" aria-hidden="true"></i></a>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-5 py-14 text-center">
                                <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-slate-100 text-slate-400"><i class="fa-solid fa-clipboard-check text-lg"></i></span>
                                <p class="mt-3 text-sm font-semibold text-slate-800">No audit records found</p>
                                <p class="mt-1 text-xs text-slate-500">Try another status or search term.</p>
                            </td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($audits->hasPages())
                <div class="border-t border-slate-200 px-5 py-4">{{ $audits->links() }}</div>
            @endif
        </section>
    </div>
    <dialog id="auditReviewModal" class="fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-xl overflow-y-auto rounded-2xl border-0 bg-white p-0 shadow-2xl backdrop:bg-slate-950/55" aria-labelledby="auditReviewModalTitle">
        <form id="auditDeleteForm" method="POST" action="#" class="hidden">
            @csrf
            @method('DELETE')
            <input type="hidden" name="return_to_queue" value="1">
        </form>
        <form id="auditReviewForm" method="POST" action="#" class="overflow-hidden rounded-2xl bg-white">
            @csrf
            @method('PUT')
            <input type="hidden" name="return_to_queue" value="1">
            <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-6 py-5">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-800"><i class="fa-solid fa-shield-halved text-xl" aria-hidden="true"></i></span>
                    <div class="min-w-0">
                        <h2 id="auditReviewModalTitle" class="text-lg font-bold text-slate-900">Review &amp; Approve Quarterly Audit</h2>
                        <p id="auditReviewSubtitle" class="mt-0.5 text-sm text-slate-600"></p>
                    </div>
                </div>
                <button type="button" data-close-audit-review class="rounded-lg p-2 text-slate-500 hover:bg-slate-100 hover:text-slate-800" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="px-6 py-5">
                @if ($errors->hasAny(['audit_date', 'validation_status', 'notes']))
                    <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">Please correct the audit details and save the decision again.</div>
                @endif
                <div class="mb-4 rounded-lg border border-slate-200 bg-slate-50 p-3.5">
                    <p class="mb-2.5 text-[11px] font-bold uppercase tracking-wide text-slate-500">Certified Inventory Snapshot</p>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div><p class="text-[11px] text-slate-500">Recorded Units</p><p id="auditSnapshotRecorded" class="text-lg font-bold text-slate-900">—</p></div>
                        <div><p class="text-[11px] text-slate-500">Active</p><p id="auditSnapshotActive" class="text-lg font-bold text-emerald-700">—</p></div>
                        <div><p class="text-[11px] text-slate-500">Defective</p><p id="auditSnapshotDefective" class="text-lg font-bold text-amber-700">—</p></div>
                        <div><p class="text-[11px] text-slate-500">Connectivity</p><p id="auditSnapshotConnectivity" class="text-sm font-bold text-slate-700">—</p></div>
                    </div>
                </div>
                <label for="reviewAuditStatus" class="mb-1.5 block text-sm font-semibold text-slate-800">Validation Status</label>
                <select id="reviewAuditStatus" name="validation_status" required class="mb-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                    @foreach (['approved' => 'Approved', 'validated' => 'Validated', 'revision_required' => 'Revision Required', 'flagged' => 'Flagged', 'pending' => 'Pending'] as $statusValue => $statusLabel)
                        <option value="{{ $statusValue }}" @selected(old('validation_status') === $statusValue)>{{ $statusLabel }}</option>
                    @endforeach
                </select>
                @error('validation_status')<p class="mb-3 text-xs text-red-700">{{ $message }}</p>@enderror
                <label for="reviewAuditDate" class="mb-1.5 mt-4 block text-sm font-semibold text-slate-800">Audit Date</label>
                <input id="reviewAuditDate" type="date" name="audit_date" required max="{{ now()->toDateString() }}" value="{{ old('audit_date') }}" class="mb-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">
                @error('audit_date')<p class="mb-3 text-xs text-red-700">{{ $message }}</p>@enderror
                <label for="reviewAuditNotes" class="mb-1.5 mt-4 block text-sm font-semibold text-slate-800">Reviewer Notes &amp; Findings</label>
                <textarea id="reviewAuditNotes" name="notes" rows="3" maxlength="5000" placeholder="Verify remarks or add revision instructions..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100">{{ old('notes') }}</textarea>
                @error('notes')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <div class="flex flex-col gap-3 border-t border-slate-200 bg-slate-50 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                <button type="submit" form="auditDeleteForm" class="inline-flex items-center justify-center gap-2 rounded-lg border border-red-300 bg-white px-3.5 py-2 text-sm font-medium text-red-800 hover:bg-red-50"><i class="fa-regular fa-trash-can" aria-hidden="true"></i>Delete Record</button>
                <div class="flex justify-end gap-3">
                    <button type="button" data-close-audit-review class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-100">Cancel</button>
                    <button type="submit" class="inline-flex items-center gap-2 rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-red-800"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Save Audit Decision</button>
                </div>
            </div>
        </form>
    </dialog>
</div>
@endsection

@section('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('auditReviewModal');
    const reviewForm = document.getElementById('auditReviewForm');
    const deleteForm = document.getElementById('auditDeleteForm');
    const preserveValues = @json($errors->hasAny(['audit_date', 'validation_status', 'notes']));

    function openReview(button, preserve = false) {
        if (!modal || !reviewForm || !deleteForm || !button) return;
        const data = button.dataset;
        reviewForm.action = data.updateUrl;
        deleteForm.action = data.deleteUrl;
        deleteForm.dataset.institutionName = data.institutionName;
        document.getElementById('auditReviewSubtitle').textContent = `${data.institutionName} • Submitted by ${data.submitterName} on ${data.formattedAuditDate}`;
        document.getElementById('auditSnapshotRecorded').textContent = data.recordedUnits;
        document.getElementById('auditSnapshotActive').textContent = data.activeUnits;
        document.getElementById('auditSnapshotDefective').textContent = data.defectiveUnits;
        const connectivity = document.getElementById('auditSnapshotConnectivity');
        connectivity.textContent = data.connectivityStatus;
        connectivity.className = `text-sm font-bold ${data.connectivityStatus === 'Recorded' ? 'text-emerald-700' : 'text-amber-700'}`;
        if (!preserve) {
            document.getElementById('reviewAuditStatus').value = data.validationStatus;
            document.getElementById('reviewAuditDate').value = data.auditDate;
            document.getElementById('reviewAuditNotes').value = data.notes;
        }
        if (!modal.open) modal.showModal();
    }

    document.querySelectorAll('[data-review-audit]').forEach(button => {
        button.addEventListener('click', () => openReview(button));
    });
    document.querySelectorAll('[data-close-audit-review]').forEach(button => {
        button.addEventListener('click', () => modal?.close());
    });
    deleteForm?.addEventListener('submit', event => {
        if (!window.confirm(`Delete the quarterly audit record for ${deleteForm.dataset.institutionName || 'this institution'}? This cannot be undone.`)) {
            event.preventDefault();
        }
    });
    modal?.addEventListener('click', event => {
        if (event.target === modal) modal.close();
    });
    modal?.addEventListener('close', () => {
        const url = new URL(window.location.href);
        if (url.searchParams.has('review_audit')) {
            url.searchParams.delete('review_audit');
            window.history.replaceState({}, '', url);
        }
    });

    const reviewAuditId = @json((string) ($reviewAuditId ?? ''));
    if (reviewAuditId) {
        const reviewButton = Array.from(document.querySelectorAll('[data-review-audit]'))
            .find(button => button.dataset.auditId === reviewAuditId);
        if (reviewButton) openReview(reviewButton, preserveValues);
    }
});
</script>
@endsection
