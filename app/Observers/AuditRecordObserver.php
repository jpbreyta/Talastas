<?php

namespace App\Observers;

use App\Models\AuditRecord;
use App\Models\Institution;
use App\Models\InstitutionAnalytics;
use App\Jobs\ProcessInstitutionAnalytics;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Str;

class AuditRecordObserver implements ShouldHandleEventsAfterCommit
{
    public function created(AuditRecord $audit): void
    {
        $this->syncInstitutionSummary((int) $audit->institution_id);

        if ($audit->triggersAnalyticsRecalculation()) {
            $this->queueAnalytics((int) $audit->institution_id);
        }
    }

    public function updated(AuditRecord $audit): void
    {
        if ($audit->wasChanged(['validation_status', 'notes', 'audit_date'])) {
            $this->syncInstitutionSummary((int) $audit->institution_id);
        }

        if (
            $audit->wasChanged('validation_status')
            && $audit->triggersAnalyticsRecalculation()
        ) {
            $this->queueAnalytics((int) $audit->institution_id);
        }
    }

    public function deleted(AuditRecord $audit): void
    {
        $this->syncInstitutionSummary((int) $audit->institution_id);
    }

    private function syncInstitutionSummary(int $institutionId): void
    {
        $latest = AuditRecord::query()
            ->where('institution_id', $institutionId)
            ->orderByDesc('audit_date')
            ->orderByDesc('audit_id')
            ->first();

        Institution::query()->whereKey($institutionId)->update([
            'last_audited_at' => $latest?->audit_date,
            'audited_by' => $latest?->user_id,
            'audit_notes' => $latest?->notes,
            'requires_audit' => $latest === null,
        ]);
    }

    private function queueAnalytics(int $institutionId): void
    {
        $analytics = InstitutionAnalytics::query()->firstOrNew([
            'institution_id' => $institutionId,
        ]);

        if (
            in_array($analytics->processing_status, ['queued', 'processing'], true)
            && filled($analytics->processing_token)
        ) {
            return;
        }

        $token = (string) Str::uuid();
        $analytics->fill([
            'processing_token' => $token,
            'processing_status' => 'queued',
            'processing_stage' => 'queued',
            'processing_started_at' => now(),
            'processing_completed_at' => null,
            'processing_error' => null,
        ])->save();

        ProcessInstitutionAnalytics::dispatch($institutionId, $token, true)->afterCommit();
    }
}
