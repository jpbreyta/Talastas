<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditRecord;
use App\Models\Institution;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = Validator::make($request->query(), [
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(AuditRecord::STATUSES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ])->validate();

        $user = $request->user();
        $query = AuditRecord::query()->with(['institution', 'auditor'])->latest('audit_date');

        if ($user->isEditor()) {
            $query->whereHas('institution.assignedUsers', fn (Builder $assigned) => $assigned->whereKey($user->id));
        }
        if (filled($validated['q'] ?? null)) {
            $needle = mb_strtolower(trim($validated['q']));
            $query->whereHas('institution', fn (Builder $institution) => $institution
                ->whereRaw('LOWER(name) LIKE ?', ['%'.$needle.'%']));
        }
        if (filled($validated['status'] ?? null)) {
            $query->where('validation_status', $validated['status']);
        }

        $audits = $query->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json([
            'data' => $audits->getCollection()->map(fn (AuditRecord $audit) => $this->serialize($audit)),
            'meta' => [
                'current_page' => $audits->currentPage(),
                'last_page' => $audits->lastPage(),
                'per_page' => $audits->perPage(),
                'total' => $audits->total(),
            ],
        ]);
    }

    public function store(Request $request, Institution $institution, NotificationService $notifications): JsonResponse
    {
        abort_unless(in_array($institution->type, ['School', 'Barangay Hall'], true), 404);
        $this->authorizeInstitution($request, $institution);

        $user = $request->user();
        $submittedStatus = $request->input('validation_status');
        if ($user->isEditor() && in_array($submittedStatus, AuditRecord::REVIEWER_STATUSES, true)) {
            throw ValidationException::withMessages([
                'validation_status' => 'Only a System Administrator can assign a review status.',
            ]);
        }

        if ($user->isAdmin() && filled($submittedStatus)) {
            Validator::make($request->all(), [
                'validation_status' => ['required', Rule::in(AuditRecord::STATUSES)],
            ])->validate();
        }

        $status = $user->isAdmin() ? ($submittedStatus ?: AuditRecord::STATUS_PENDING) : AuditRecord::STATUS_PENDING;
        Validator::make($request->all(), [
            'audit_date' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        $audit = DB::transaction(fn () => AuditRecord::create([
            'institution_id' => $institution->id,
            'user_id' => $user->id,
            'audit_date' => $request->input('audit_date'),
            'validation_status' => $status,
            'notes' => $request->input('notes'),
        ]));

        $notifications->auditSubmitted(
            $user,
            $institution->name,
            $institution->id,
            $audit->audit_id,
            $audit->validation_status,
            route('institutions.show', $institution, false)
        );

        return response()->json(['data' => $this->serialize($audit->load(['institution', 'auditor']))], 201);
    }

    public function update(Request $request, AuditRecord $audit, NotificationService $notifications): JsonResponse
    {
        $this->authorizeInstitution($request, $audit->institution);
        $user = $request->user();
        $validated = Validator::make($request->all(), [
            'audit_date' => ['required', 'date', 'before_or_equal:today'],
            'validation_status' => ['required', Rule::in(
                $user->isAdmin() ? AuditRecord::STATUSES : [$audit->validation_status]
            )],
            'notes' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        $previousStatus = $audit->validation_status;
        DB::transaction(fn () => $audit->update($validated));
        $audit->refresh()->load(['institution', 'auditor']);

        if ($previousStatus !== $audit->validation_status) {
            $notifications->auditStatusChanged(
                $audit->auditor,
                $audit->institution->name,
                $audit->validation_status,
                $audit->institution_id,
                $audit->audit_id,
                route('institutions.show', $audit->institution, false)
            );
        }

        return response()->json(['data' => $this->serialize($audit)]);
    }

    public function destroy(Request $request, AuditRecord $audit): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $audit->delete();

        return response()->json(['message' => 'Audit record deleted.']);
    }

    private function authorizeInstitution(Request $request, Institution $institution): void
    {
        $user = $request->user();
        if ($user->isEditor() && ! $user->canAccessInstitution($institution)) {
            abort(403, 'You are not assigned to this institution.');
        }
    }

    private function serialize(AuditRecord $audit): array
    {
        return [
            'audit_id' => $audit->audit_id,
            'institution_id' => $audit->institution_id,
            'institution' => $audit->institution?->name,
            'auditor_id' => $audit->user_id,
            'auditor' => $audit->auditor?->name,
            'audit_date' => $audit->audit_date?->toDateString(),
            'validation_status' => $audit->validation_status,
            'notes' => $audit->notes,
            'created_at' => $audit->created_at?->toIso8601String(),
            'updated_at' => $audit->updated_at?->toIso8601String(),
        ];
    }
}
