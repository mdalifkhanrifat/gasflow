<?php

namespace App\Actions\Audit;

use App\Models\Audit\AuditLog;
use App\Services\Lifecycle\DatabaseContext;

/**
 * Writes one audit entry within its organization (row-level security accepts
 * an entry only in the organization's context), whatever organization the
 * request is in. The actor is filled from app.user_id by the database. An
 * entry without an organization is the actor's own (such as turning
 * two-factor on; V7.31, D63).
 */
final class RecordAuditEntry
{
    public function __construct(private readonly DatabaseContext $database) {}

    public function handle(
        ?int $organizationId,
        string $action,
        string $subjectType,
        int $subjectId,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?string $reason = null,
    ): AuditLog {
        return $this->database->temporarily(['organization_id' => $organizationId], fn (): AuditLog => AuditLog::query()->create([
            'organization_id' => $organizationId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 500),
            'reason' => $reason,
        ]));
    }
}
