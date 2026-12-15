<?php

namespace App\Support\Audit;

use App\Models\AuditLog;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Api\RequestId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records sensitive tenant administration actions in audit_logs.
 *
 * Callers must pass only safe values: never passwords, tokens, cookies,
 * API keys or unnecessary personal data. Personal fields should be
 * recorded by name only (see self::changedFields()).
 */
final class AuditLogger
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Request $request,
    ) {}

    /**
     * @param  array<string, mixed>|null  $safeChanges
     */
    public function record(
        string $action,
        string $resourceType,
        ?string $resourcePublicId,
        ?array $safeChanges = null,
        ?string $reason = null,
    ): void {
        $log = new AuditLog;

        $log->forceFill([
            'actor_user_id' => $this->request->user()?->getAuthIdentifier(),
            'actor_membership_id' => $this->context->membership()->getKey(),
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_public_id' => $resourcePublicId,
            'correlation_id' => RequestId::get($this->request),
            'safe_changes' => $safeChanges,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);

        $log->save();
    }

    /**
     * Records an action taken by the system (a queued job without a user),
     * for an explicit tenant. No actor is recorded.
     *
     * @param  array<string, mixed>|null  $safeChanges
     */
    public function recordSystem(
        int $tenantId,
        string $action,
        string $resourceType,
        ?string $resourcePublicId,
        ?array $safeChanges = null,
    ): void {
        DB::table('audit_logs')->insert([
            'tenant_id' => $tenantId,
            'actor_user_id' => null,
            'actor_membership_id' => null,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_public_id' => $resourcePublicId,
            'correlation_id' => (string) Str::uuid(),
            'safe_changes' => $safeChanges === null ? null : json_encode($safeChanges, JSON_THROW_ON_ERROR),
            'reason' => null,
            'occurred_at' => now(),
            'created_at' => now(),
        ]);
    }

    /**
     * Describes changes as old/new values for non-personal fields and by
     * name only for personal fields.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<string>  $personalFields
     * @return array<string, mixed>
     */
    public static function changedFields(array $before, array $after, array $personalFields = []): array
    {
        $changes = [];

        foreach ($after as $field => $value) {
            if (! array_key_exists($field, $before) || $before[$field] === $value) {
                continue;
            }

            $changes[$field] = in_array($field, $personalFields, true)
                ? ['changed' => true]
                : ['from' => $before[$field], 'to' => $value];
        }

        return $changes;
    }
}
