<?php

namespace App\Http\Controllers;

use App\Models\AuditRecord;
use App\Models\Institution;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule; 
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuditController extends Controller
{
    public function index(Request $request): View
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(AuditRecord::STATUSES)],
            'review_audit' => ['nullable', 'integer', Rule::exists('audit_records', 'audit_id')],
        ]);

        $user = $request->user();
        abort_unless($user?->isAdmin(), 403);

        $counts = AuditRecord::query()
            ->selectRaw('validation_status, COUNT(*) as aggregate')
            ->groupBy('validation_status')
            ->pluck('aggregate', 'validation_status');
        $statusCounts = collect(AuditRecord::STATUSES)
            ->mapWithKeys(fn (string $status): array => [$status => (int) ($counts[$status] ?? 0)]);

        $query = AuditRecord::query()
            ->with(['institution.barangay', 'institution.ictInventory', 'institution.internetConnections', 'auditor'])
            ->latest('audit_date');

        $reviewAuditId = $request->input('review_audit');
        if (filled($reviewAuditId)) {
            $query->whereKey($reviewAuditId);
        }

        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $query->whereHas('institution', function ($q) use ($search): void {
                $needle = '%' . mb_strtolower($search) . '%';
                $q->whereRaw('LOWER(name) LIKE ?', [$needle])
                    ->orWhereHas('barangay', fn ($barangay) => $barangay->whereRaw('LOWER(name) LIKE ?', [$needle]));
            });
        }

        $status = trim((string) $request->query('status', ''));
        if (in_array($status, AuditRecord::STATUSES, true)) {
            $query->where('validation_status', $status);
        }

        $audits = $query->paginate(20)->withQueryString();

        $totalSubmissions = AuditRecord::query()->count();
        $pendingCount = $statusCounts[AuditRecord::STATUS_PENDING];
        $verifiedCount = $statusCounts[AuditRecord::STATUS_APPROVED] + $statusCounts[AuditRecord::STATUS_VALIDATED];
        $attentionCount = $statusCounts[AuditRecord::STATUS_REVISION_REQUIRED] + $statusCounts[AuditRecord::STATUS_FLAGGED];

        return view('audits.index', compact(
            'audits',
            'statusCounts',
            'totalSubmissions',
            'pendingCount',
            'verifiedCount',
            'attentionCount',
            'reviewAuditId'
        ));
    }

    public function create(Institution $institution): View
    {
        abort_unless(
            in_array($institution->type, ['School', 'Barangay Hall'], true),
            404
        );

        $user = request()->user();

        if ($user->isEditor() && ! $user->canAccessInstitution($institution)) {
            abort(403, 'You are not assigned to this institution.');
        }

        $statusOptions = $user->isAdmin()
            ? AuditRecord::STATUSES
            : [AuditRecord::STATUS_PENDING];

        return view('audits.create', compact('institution', 'statusOptions'));
    }

    public function store(
        Request $request,
        Institution $institution,
        NotificationService $notificationService
    ): RedirectResponse {
        abort_unless(
            in_array($institution->type, ['School', 'Barangay Hall'], true),
            404
        );

        $user = $request->user();

        if ($user->isEditor() && ! $user->canAccessInstitution($institution)) {
            abort(403, 'You are not assigned to this institution.');
        }

        $submittedStatus = $request->input('validation_status');
        if ($user->isEditor() && in_array($submittedStatus, AuditRecord::REVIEWER_STATUSES, true)) {
            throw ValidationException::withMessages([
                'validation_status' => 'Only a System Administrator can assign a review status.',
            ]);
        }

        if ($user->isAdmin() && filled($submittedStatus)) {
            $request->validate(['validation_status' => ['required', Rule::in(AuditRecord::STATUSES)]]);
        }

        $validationStatus = $user->isAdmin()
            ? ($submittedStatus ?: AuditRecord::STATUS_PENDING)
            : AuditRecord::STATUS_PENDING;

        $validated = $request->validate([
            'audit_date' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $auditRecord = DB::transaction(function () use ($institution, $user, $validated, $validationStatus): AuditRecord {
            return AuditRecord::create([
                'institution_id' => $institution->id,
                'user_id' => $user->id,
                'audit_date' => $validated['audit_date'],
                'validation_status' => $validationStatus,
                'notes' => $validated['notes'] ?? null,
            ]);
        });

        $notificationService->auditSubmitted(
            $user,
            $institution->name,
            $institution->id,
            $auditRecord->audit_id,
            $auditRecord->validation_status,
            route('institutions.show', $institution, false)
        );

        return redirect()
            ->route('institutions.show', $institution)
            ->with('success', 'Audit submitted successfully.');
    }

    public function edit(AuditRecord $audit): View
    {
        $user = request()->user();

        if ($user->isEditor() && ! $user->canAccessInstitution($audit->institution)) {
            abort(403, 'You are not assigned to this institution.');
        }

        $audit->load('institution');
        $statusOptions = request()->user()->isAdmin()
            ? AuditRecord::STATUSES
            : [$audit->validation_status];

        return view('audits.edit', compact('audit', 'statusOptions'));
    }

    public function update(
        Request $request,
        AuditRecord $audit,
        NotificationService $notificationService
    ): RedirectResponse {
        $user = $request->user();

        if ($user->isEditor() && ! $user->canAccessInstitution($audit->institution)) {
            abort(403, 'You are not assigned to this institution.');
        }

        $editorAllowedStatuses = in_array($audit->validation_status, [
            AuditRecord::STATUS_PENDING,
            AuditRecord::STATUS_FLAGGED,
            AuditRecord::STATUS_REVISION_REQUIRED,
        ], true)
            ? [AuditRecord::STATUS_PENDING]
            : [$audit->validation_status];

        $rules = [
            'audit_date' => ['required', 'date', 'before_or_equal:today'],
            'validation_status' => ['required', Rule::in(
                $user->isAdmin() ? AuditRecord::STATUSES : $editorAllowedStatuses
            )],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];

        try {
            $validated = $request->validate($rules);
        } catch (ValidationException $exception) {
            if ($user->isAdmin() && $request->boolean('return_to_queue')) {
                return redirect()
                    ->route('audits.index', ['review_audit' => $audit->audit_id])
                    ->withErrors($exception->errors())
                    ->withInput();
            }

            throw $exception;
        }

        $previousStatus = $audit->validation_status;

        DB::transaction(function () use ($audit, $validated): void {
            $audit->update([
                'audit_date' => $validated['audit_date'],
                'validation_status' => $validated['validation_status'],
                'notes' => $validated['notes'] ?? null,
            ]);

        });

        if ($previousStatus !== $validated['validation_status']) {
            $notificationService->auditStatusChanged(
                $audit->auditor,
                $audit->institution->name,
                $validated['validation_status'],
                $audit->institution_id,
                $audit->audit_id,
                route('institutions.show', $audit->institution, false)
            );
        }

        if ($user->isAdmin() && $request->boolean('return_to_queue')) {
            return redirect()
                ->route('audits.index')
                ->with('success', 'Audit decision saved for ' . $audit->institution->name . '.');
        }

        return redirect()
            ->route('institutions.show', $audit->institution_id)
            ->with('success', $user->isAdmin() ? 'Audit review saved successfully.' : 'Quarterly audit updated and resubmitted successfully.');
    }

    public function destroy(AuditRecord $audit): RedirectResponse
    {
        abort_unless(request()->user()->isAdmin(), 403);

        $institutionId = $audit->institution_id;
        $audit->delete();

        if (request()->user()->isAdmin() && request()->boolean('return_to_queue')) {
            return redirect()->route('audits.index')->with('success', 'Audit record deleted successfully.');
        }

        return redirect()
            ->route('institutions.show', $institutionId)
            ->with('success', 'Audit record deleted successfully.');
    }
}
