<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\TalastasNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class NotificationService
{
    public function auditSubmitted(
        User $submitter,
        string $institutionName,
        int|string|null $institutionId = null,
        int|string|null $auditId = null,
        string $status = 'pending',
        ?string $actionUrl = null,
    ): void {
        $normalizedStatus = Str::lower(trim($status));
        $submitter->notify(new TalastasNotification(
            category: 'audit.submitted',
            title: $normalizedStatus === 'pending' ? 'Audit submission received' : 'Audit record created',
            message: $normalizedStatus === 'pending'
                ? "Your quarterly ICT audit for {$institutionName} was submitted and is awaiting validation."
                : "Your quarterly ICT audit for {$institutionName} was recorded as ".Str::headline($normalizedStatus).'.',
            actionUrl: $actionUrl,
            metadata: array_filter([
                'institution_id' => $institutionId,
                'audit_id' => $auditId,
                'status' => $normalizedStatus,
            ], fn ($value) => $value !== null),
        ));

        $adminActionUrl = $auditId !== null
            ? route('audits.index', ['review_audit' => $auditId], false)
            : $actionUrl;

        $this->administrators()
            ->reject(fn (User $user): bool => $user->is($submitter))
            ->each(fn (User $admin) => $admin->notify(
                new TalastasNotification(
                    category: $normalizedStatus === 'pending' ? 'audit.review_required' : 'audit.submitted',
                    title: $normalizedStatus === 'pending' ? 'ICT audit requires validation' : 'ICT audit record created',
                    message: $normalizedStatus === 'pending'
                        ? "A quarterly ICT audit for {$institutionName} is ready for review."
                        : "A quarterly ICT audit for {$institutionName} was recorded as ".Str::headline($normalizedStatus).'.',
                    actionUrl: $adminActionUrl,
                    metadata: array_filter([
                        'institution_id' => $institutionId,
                        'audit_id' => $auditId,
                        'status' => $normalizedStatus,
                    ], fn ($value) => $value !== null),
                )
            ));
    }

    public function auditStatusChanged(
        User $submitter,
        string $institutionName,
        string $status,
        int|string|null $institutionId = null,
        int|string|null $auditId = null,
        ?string $actionUrl = null,
    ): void {
        $normalizedStatus = Str::lower(trim($status));

        [$title, $message] = match ($normalizedStatus) {
            'validated', 'approved' => [
                'Audit validated',
                "The ICT audit for {$institutionName} has been validated.",
            ],
            'flagged', 'needs_revision', 'revision_required' => [
                'Audit requires attention',
                "The ICT audit for {$institutionName} was flagged for review or correction.",
            ],
            default => [
                'Audit status updated',
                "The ICT audit for {$institutionName} is now " . Str::headline($normalizedStatus) . '.',
            ],
        };

        $submitter->notify(new TalastasNotification(
            category: 'audit.status_changed',
            title: $title,
            message: $message,
            actionUrl: $actionUrl,
            metadata: array_filter([
                'institution_id' => $institutionId,
                'audit_id' => $auditId,
                'status' => $normalizedStatus,
            ], fn ($value) => $value !== null),
        ));
    }

    public function analysisCompleted(
        iterable $recipients,
        string $institutionName,
        int|string|null $institutionId = null,
        int|string|null $analysisId = null,
        ?string $actionUrl = null,
    ): void {
        collect($recipients)
            ->filter(fn ($user): bool => $user instanceof User)
            ->unique('id')
            ->each(fn (User $user) => $user->notify(
                new TalastasNotification(
                    category: 'analytics.completed',
                    title: 'Gap analysis completed',
                    message: "Updated ICT gap analytics are available for {$institutionName}.",
                    actionUrl: $actionUrl,
                    metadata: array_filter([
                        'institution_id' => $institutionId,
                        'analysis_id' => $analysisId,
                    ], fn ($value) => $value !== null),
                )
            ));
    }

    public function accountSecurityChanged(User $user, string $message): void
    {
        $user->notify(new TalastasNotification(
            category: 'account.security',
            title: 'Account security updated',
            message: $message,
            actionUrl: '/profile',
        ));
    }

    private function administrators(): Collection
    {
        return User::query()
            ->where('role', 'admin')
            ->get();
    }
}
