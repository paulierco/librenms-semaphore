<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Built-in Change Approval Queue & ServiceNow Change Ticket Integration (3.8).
 *
 * Supports single-approver (`high` risk) and multi-approver (`critical` risk)
 * change approvals, separation of duties (requester cannot self-approve),
 * change ticket format validation (`CHG0012345`), and optional ServiceNow
 * REST work-notes updates.
 */
class ChangeApprovalService
{
    public const TABLE = 'semaphore_approvals';

    public const TYPE_SINGLE = 'single';
    public const TYPE_ROLLOUT = 'rollout';

    private static bool $tableChecked = false;

    /** Reset static table-checked cache (used in unit/integration tests switching DB connections). */
    public static function resetTableCheckCache(): void
    {
        self::$tableChecked = false;
    }

    public function ensureTable(): bool
    {
        if (self::$tableChecked) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                Log::warning('Semaphore plugin: table missing — run php artisan migrate', ['table' => self::TABLE]);

                return false;
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_approvals table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /**
     * Validate a ServiceNow / ITSM change ticket identifier (e.g. CHG0012345).
     */
    public static function validateTicketFormat(?string $ticket, ?string $pattern = null): string
    {
        $clean = strtoupper(trim((string) ($ticket ?? '')));
        if ($clean === '') {
            throw new InvalidArgumentException('An approved Change Ticket number (e.g. CHG0012345) is required for this template.');
        }
        $regex = trim((string) ($pattern ?? config('semaphore.servicenow_ticket_regex', '/\ACHG[0-9]{6,10}\z/i')));
        if ($regex === '' || @preg_match($regex, '') === false) {
            $regex = '/\ACHG[0-9]{6,10}\z/i';
        }
        if (! preg_match($regex, $clean)) {
            throw new InvalidArgumentException("Invalid change ticket format '{$clean}'. Expected format matching {$regex}.");
        }

        return $clean;
    }

    /**
     * Pure state transition for recording an approval vote (enforces separation of duties
     * and multi-approver threshold for critical changes).
     *
     * @param array<string,mixed> $record
     * @return array{status:string,approvals:list<array{user_id:int,username:string,at:string}>}
     */
    public static function applyApprovalVote(array $record, int $approverUserId, string $approverUsername): array
    {
        if (($record['status'] ?? '') !== 'pending') {
            throw new InvalidArgumentException('Only pending change requests can be approved.');
        }
        if ($approverUserId > 0 && $approverUserId === (int) ($record['requester_user_id'] ?? 0)) {
            throw new InvalidArgumentException('Separation of duties: the requester cannot approve their own change request.');
        }

        $approvals = is_array($record['approvals'] ?? null) ? $record['approvals'] : [];
        foreach ($approvals as $existing) {
            if ((int) ($existing['user_id'] ?? 0) === $approverUserId && $approverUserId > 0) {
                throw new InvalidArgumentException('You have already approved this change request.');
            }
        }
        $approvals[] = [
            'user_id' => $approverUserId,
            'username' => $approverUsername,
            'at' => gmdate('c'),
        ];

        $required = max(1, (int) ($record['required_approvals'] ?? 1));
        $nextStatus = count($approvals) >= $required ? 'approved' : 'pending';

        return ['status' => $nextStatus, 'approvals' => $approvals];
    }

    /**
     * Compute a deterministic, order-independent SHA-256 hash over execution parameters
     * so approval records and ExecutionOrchestrator always agree on the exact same hash.
     *
     * @param array<string,mixed> $params
     */
    public static function computeCanonicalParamsHash(array $params): string
    {
        $deviceIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($params['device_ids'] ?? null) ? $params['device_ids'] : []),
            static fn (int $id): bool => $id > 0
        )));
        sort($deviceIds, SORT_NUMERIC);

        // Normalize survey values identically for createRequest() and ExecutionOrchestrator:
        // trim strings, cast scalars to canonical string, drop empty/null optional entries.
        $rawSurvey = is_array($params['survey'] ?? null) ? $params['survey'] : [];
        $survey = [];
        foreach ($rawSurvey as $k => $v) {
            $key = trim((string) $k);
            if ($key === '' || $v === null) {
                continue;
            }
            if (is_bool($v)) {
                $val = $v ? 'true' : 'false';
            } elseif (is_scalar($v)) {
                $val = trim((string) $v);
            } else {
                $val = (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if ($val === '') {
                continue;
            }
            $survey[$key] = $val;
        }
        ksort($survey);

        $canonical = [
            'project_id' => (int) ($params['project_id'] ?? 0),
            'template_id' => (int) ($params['template_id'] ?? 0),
            'device_ids' => $deviceIds,
            'dry_run' => (bool) ($params['dry_run'] ?? false),
            'diff' => (bool) ($params['diff'] ?? false),
            'tags' => trim((string) ($params['tags'] ?? '')),
            'skip_tags' => trim((string) ($params['skip_tags'] ?? '')),
            'git_branch' => trim((string) ($params['git_branch'] ?? '')),
            'survey' => $survey,
        ];

        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Validate and resolve authoritative approval request metadata from template policy,
     * rejecting unauthorized device IDs (never silently dropping) and validating ticket format.
     *
     * @param array<string,mixed> $policy Resolved from TemplatePolicyService::resolveEffectivePolicy()
     * @param list<int> $requestedDeviceIds
     * @param list<int> $authorizedDeviceIds
     * @return array{
     *   risk_level:string,
     *   required_approvals:int,
     *   device_ids:list<int>,
     *   change_ticket:?string
     * }
     */
    public static function resolveRequestMetadata(
        array $policy,
        array $requestedDeviceIds,
        array $authorizedDeviceIds,
        ?string $changeTicket = null,
    ): array {
        $reqIds = array_values(array_unique(array_filter(array_map('intval', $requestedDeviceIds), static fn (int $id): bool => $id > 0)));
        $authIds = array_values(array_unique(array_filter(array_map('intval', $authorizedDeviceIds), static fn (int $id): bool => $id > 0)));

        if ($reqIds === []) {
            throw new InvalidArgumentException('At least one target device ID is required for an approval request.');
        }

        $rejectedIds = array_values(array_diff($reqIds, $authIds));
        if ($rejectedIds !== []) {
            throw new InvalidArgumentException(
                'Not authorized to request approval for device ID(s): '.implode(', ', $rejectedIds).'.'
            );
        }

        $risk = TemplatePolicyService::normalizeRisk((string) ($policy['risk_level'] ?? TemplatePolicyService::RISK_HIGH), true);
        $minRequired = $risk === TemplatePolicyService::RISK_CRITICAL ? 2 : 1;
        $policyRequired = isset($policy['required_approvals']) ? (int) $policy['required_approvals'] : $minRequired;
        $requiredApprovals = max($minRequired, $policyRequired);

        $cleanTicket = null;
        if ($changeTicket !== null && trim($changeTicket) !== '') {
            $cleanTicket = self::validateTicketFormat($changeTicket);
        }

        return [
            'risk_level' => $risk,
            'required_approvals' => $requiredApprovals,
            'device_ids' => $authIds,
            'change_ticket' => $cleanTicket,
        ];
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    public function createRequest(array $data): array
    {
        if (! $this->ensureTable()) {
            throw new RuntimeException('Approvals table is unavailable.');
        }
        $risk = TemplatePolicyService::normalizeRisk((string) ($data['risk_level'] ?? TemplatePolicyService::RISK_HIGH), true);
        $minRequired = $risk === TemplatePolicyService::RISK_CRITICAL ? 2 : 1;
        $reqCount = max($minRequired, (int) ($data['required_approvals'] ?? $minRequired));

        $approvalType = strtolower(trim((string) ($data['approval_type'] ?? self::TYPE_SINGLE)));
        if (! in_array($approvalType, [self::TYPE_SINGLE, self::TYPE_ROLLOUT], true)) {
            throw new InvalidArgumentException("Invalid approval_type '{$approvalType}'. Expected 'single' or 'rollout'.");
        }

        $cleanTicket = null;
        if (isset($data['change_ticket']) && is_string($data['change_ticket']) && trim($data['change_ticket']) !== '') {
            $cleanTicket = self::validateTicketFormat($data['change_ticket']);
        }

        $now = now();
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        if (isset($data['reason']) && is_string($data['reason']) && trim($data['reason']) !== '') {
            $payload['reason'] = substr(trim($data['reason']), 0, 500);
        } elseif (isset($payload['reason']) && is_string($payload['reason'])) {
            $payload['reason'] = substr(trim($payload['reason']), 0, 500);
        }
        $prepared = is_array($payload['prepared_params'] ?? null) ? $payload['prepared_params'] : [];
        $planHash = trim((string) ($data['plan_hash'] ?? $payload['plan_hash'] ?? ''));

        if ($approvalType === self::TYPE_ROLLOUT && $planHash === '') {
            throw new InvalidArgumentException('Rollout approvals must include a non-empty plan_hash.');
        }

        $paramsHash = ! empty($data['params_hash'])
            ? (string) $data['params_hash']
            : (! empty($payload['params_hash'])
                ? (string) $payload['params_hash']
                : self::computeCanonicalParamsHash([
                    'project_id' => (int) ($data['project_id'] ?? 0),
                    'template_id' => (int) ($data['template_id'] ?? 0),
                    'device_ids' => $payload['device_ids'] ?? [],
                    'dry_run' => $prepared['dry_run'] ?? $payload['dry_run'] ?? false,
                    'diff' => $prepared['diff'] ?? $payload['diff'] ?? false,
                    'tags' => $prepared['tags'] ?? $payload['tags'] ?? '',
                    'skip_tags' => $prepared['skip_tags'] ?? $payload['skip_tags'] ?? '',
                    'git_branch' => $prepared['git_branch'] ?? $payload['git_branch'] ?? '',
                    'survey' => $prepared['survey'] ?? $payload['survey'] ?? [],
                ]));
        $payload['params_hash'] = $paramsHash;
        if ($planHash !== '') {
            $payload['plan_hash'] = $planHash;
        }
        $payload['approval_type'] = $approvalType;

        if ($approvalType === self::TYPE_ROLLOUT) {
            $defaultTtl = function_exists('config') ? (int) config('semaphore.rollout_approval_ttl_hours', 168) : 168;
            $ttlHours = max(1, min(720, (int) ($data['ttl_hours'] ?? $defaultTtl)));
        } else {
            $defaultTtl = function_exists('config') ? (int) config('semaphore.approval_ttl_hours', 24) : 24;
            $ttlHours = max(1, min(168, (int) ($data['ttl_hours'] ?? $defaultTtl)));
        }

        $expiresAt = ! empty($data['expires_at'])
            ? (string) $data['expires_at']
            : gmdate('Y-m-d H:i:s', time() + ($ttlHours * 3600));

        $insert = [
            'project_id' => (int) $data['project_id'],
            'template_id' => (int) $data['template_id'],
            'template_name' => substr((string) ($data['template_name'] ?? ''), 0, 160),
            'risk_level' => substr($risk, 0, 16),
            'change_ticket' => $cleanTicket !== null ? substr($cleanTicket, 0, 64) : null,
            'requester_user_id' => (int) ($data['requester_user_id'] ?? 0),
            'requester_username' => substr((string) ($data['requester_username'] ?? ''), 0, 100),
            'required_approvals' => $reqCount,
            'approvals_json' => json_encode([]),
            'status' => 'pending',
            'approval_type' => $approvalType,
            'target_summary' => substr((string) ($data['target_summary'] ?? ''), 0, 255),
            'payload_json' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'params_hash' => $paramsHash,
            'plan_hash' => $planHash !== '' ? substr($planHash, 0, 64) : null,
            'expires_at' => $expiresAt,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $id = (int) DB::table(self::TABLE)->insertGetId($insert);
        $created = $this->find($id) ?? ($data + [
            'id' => $id,
            'status' => 'pending',
            'approval_type' => $approvalType,
            'risk_level' => $risk,
            'required_approvals' => $reqCount,
            'params_hash' => $paramsHash,
            'plan_hash' => $planHash !== '' ? $planHash : null,
            'expires_at' => $expiresAt,
        ]);

        NotificationService::queueEvent('approval_requested', [
            'template' => (string) ($created['template_name'] ?? ('Template #'.(int) ($data['template_id'] ?? 0))),
            'targets' => is_array($payload['target_hostnames'] ?? null) ? array_values($payload['target_hostnames']) : [],
            'actor' => (string) ($data['requester_username'] ?? ''),
            'status' => 'pending',
            'url' => '/plugin/semaphore#approvals',
            'detail' => (string) ($payload['reason'] ?? ''),
        ]);

        return $created;
    }

    /** @return ?array<string,mixed> */
    public function find(int $id): ?array
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('id', $id)->first();

        return $row !== null ? $this->hydrate($row) : null;
    }

    /** @return list<array<string,mixed>> */
    public function recent(?int $projectId = null, int $limit = 30): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        $q = DB::table(self::TABLE)->orderByDesc('id')->limit(max(1, min(100, $limit)));
        if ($projectId !== null && $projectId > 0) {
            $q->where('project_id', $projectId);
        }
        $out = [];
        foreach ($q->get() as $row) {
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    /**
     * Count non-expired pending approval requests awaiting action from $approverUserId
     * where the user is an eligible approver (excludes self-requested, already-voted,
     * expired, and out-of-scope requests).
     *
     * @param ?array{role:string,scope?:array<string,mixed>} $roleRecord
     */
    public function waitingCountForApprover(
        int $approverUserId,
        ?int $projectId = null,
        bool $isGlobalAdmin = false,
        ?array $roleRecord = null,
        ?int $nowTs = null,
    ): int {
        if (! $this->ensureTable()) {
            return 0;
        }
        $now = $nowTs ?? time();
        $q = DB::table(self::TABLE)->where('status', 'pending');
        if ($projectId !== null && $projectId > 0) {
            $q->where('project_id', $projectId);
        }
        $count = 0;
        foreach ($q->get(['project_id', 'template_id', 'risk_level', 'requester_user_id', 'approvals_json', 'expires_at']) as $row) {
            if ($approverUserId > 0 && (int) ($row->requester_user_id ?? 0) === $approverUserId) {
                continue;
            }
            $expiresAt = isset($row->expires_at) ? trim((string) $row->expires_at) : '';
            if ($expiresAt !== '') {
                $expTs = strtotime($expiresAt);
                if ($expTs !== false && $expTs < $now) {
                    continue;
                }
            }
            $eligible = false;
            if ($isGlobalAdmin) {
                $eligible = true;
            } elseif ($roleRecord !== null && class_exists(AutomationRbacService::class)) {
                $eval = AutomationRbacService::evaluate(
                    (string) $roleRecord['role'],
                    'approve_changes',
                    is_array($roleRecord['scope'] ?? null) ? $roleRecord['scope'] : [],
                    [
                        'project_id' => (int) ($row->project_id ?? 0),
                        'risk_level' => (string) ($row->risk_level ?? ''),
                    ]
                );
                $eligible = $eval['decision'] === 'allow';
            }
            if (! $eligible) {
                continue;
            }
            $votes = is_string($row->approvals_json ?? null) ? json_decode($row->approvals_json, true) : [];
            $alreadyVoted = false;
            if (is_array($votes) && $approverUserId > 0) {
                foreach ($votes as $v) {
                    if ((int) ($v['user_id'] ?? 0) === $approverUserId) {
                        $alreadyVoted = true;
                        break;
                    }
                }
            }
            if (! $alreadyVoted) {
                $count++;
            }
        }

        return $count;
    }

    /** @return array<string,mixed> */
    public function approve(int $id, int $approverUserId, string $approverUsername, ?string $note = null): array
    {
        if (! $this->ensureTable()) {
            throw new RuntimeException('Change approvals table is unavailable.');
        }

        return DB::transaction(function () use ($id, $approverUserId, $approverUsername, $note): array {
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            if ($row === null) {
                throw new RuntimeException("Change approval request #{$id} not found.");
            }
            $rec = $this->hydrate($row);
            $next = self::applyApprovalVote($rec, $approverUserId, $approverUsername);

            DB::table(self::TABLE)->where('id', $id)->where('status', 'pending')->update([
                'status' => $next['status'],
                'approvals_json' => json_encode($next['approvals']),
                'decision_note' => $note !== null ? substr(trim($note), 0, 255) : $rec['decision_note'],
                'updated_at' => now(),
            ]);

            $updated = $this->find($id) ?? $rec;
            NotificationService::queueEvent('approval_decided', [
                'template' => (string) ($updated['template_name'] ?? ('Template #'.(int) ($updated['template_id'] ?? 0))),
                'targets' => is_array($updated['payload']['target_hostnames'] ?? null) ? array_values($updated['payload']['target_hostnames']) : [],
                'actor' => $approverUsername,
                'status' => (string) ($updated['status'] ?? $next['status']),
                'url' => '/plugin/semaphore#approvals',
                'detail' => $note !== null ? $note : "Approval #{$id} updated to {$next['status']}.",
            ]);

            return $updated;
        });
    }

    /** @return array<string,mixed> */
    public function reject(int $id, string $approverUsername, ?string $note = null): array
    {
        if (! $this->ensureTable()) {
            throw new RuntimeException('Change approvals table is unavailable.');
        }

        return DB::transaction(function () use ($id, $approverUsername, $note): array {
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            if ($row === null) {
                throw new RuntimeException("Change approval request #{$id} not found.");
            }
            $rec = $this->hydrate($row);
            if ($rec['status'] !== 'pending') {
                throw new InvalidArgumentException('Only pending change requests can be rejected.');
            }

            DB::table(self::TABLE)->where('id', $id)->where('status', 'pending')->update([
                'status' => 'rejected',
                'decision_note' => substr("Rejected by {$approverUsername}".($note ? ": {$note}" : ''), 0, 255),
                'updated_at' => now(),
            ]);

            $updated = $this->find($id) ?? $rec;
            NotificationService::queueEvent('approval_decided', [
                'template' => (string) ($updated['template_name'] ?? ('Template #'.(int) ($updated['template_id'] ?? 0))),
                'targets' => is_array($updated['payload']['target_hostnames'] ?? null) ? array_values($updated['payload']['target_hostnames']) : [],
                'actor' => $approverUsername,
                'status' => 'rejected',
                'url' => '/plugin/semaphore#approvals',
                'detail' => $note !== null ? $note : "Approval #{$id} rejected.",
            ]);

            return $updated;
        });
    }

    /**
     * Pure validation helper verifying an approval record matches the requested execution scope (#3).
     * Fails closed on empty device scope, expired approvals, mismatched executor, or tampered params hash.
     *
     * @param ?array<string,mixed> $record
     * @param list<int> $deviceIds
     * @return array{valid:bool,reason:string}
     */
    public static function validateApprovedRecord(
        ?array $record,
        int $projectId,
        int $templateId,
        array $deviceIds,
        int $actorUserId = 0,
        ?string $paramsHash = null,
        ?int $nowTs = null,
    ): array {
        if ($record === null) {
            return ['valid' => false, 'reason' => 'Approval record not found.'];
        }
        $status = strtolower(trim((string) ($record['status'] ?? '')));
        if ($status !== 'approved') {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} is in '{$status}' state (must be 'approved' and unconsumed)."];
        }
        $approvalType = strtolower(trim((string) ($record['approval_type'] ?? self::TYPE_SINGLE)));
        if ($approvalType !== self::TYPE_SINGLE) {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} is a '{$approvalType}' approval and cannot be used for a single execution."];
        }
        if ((int) ($record['project_id'] ?? 0) !== $projectId) {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} belongs to a different Semaphore project."];
        }
        if ((int) ($record['template_id'] ?? 0) !== $templateId) {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} is for a different template."];
        }

        // Check expiration — missing or expired timestamp fails closed.
        $expiresAt = trim((string) ($record['expires_at'] ?? ''));
        if ($expiresAt === '') {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} has no expiration timestamp (failing closed)."];
        }
        $expTs = strtotime($expiresAt);
        $now = $nowTs ?? time();
        if ($expTs === false || $expTs < $now) {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} expired at {$expiresAt}."];
        }

        // Bind consumption to requester when recorded
        $requesterId = (int) ($record['requester_user_id'] ?? 0);
        if ($actorUserId > 0 && $requesterId > 0 && $actorUserId !== $requesterId) {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} belongs to a different requester and cannot be consumed by another user."];
        }

        $payload = is_array($record['payload'] ?? null) ? $record['payload'] : [];
        $approvedIds = is_array($payload['device_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('intval', $payload['device_ids']), static fn (int $id): bool => $id > 0)))
            : [];
        if ($approvedIds === []) {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} has an empty device scope (failing closed)."];
        }
        if ($deviceIds !== []) {
            $missing = array_values(array_diff(array_map('intval', $deviceIds), $approvedIds));
            if ($missing !== []) {
                return ['valid' => false, 'reason' => "Approval #{$record['id']} does not cover target device ID(s): ".implode(', ', $missing).'.'];
            }
        }

        // Verify immutable params_hash — fail closed if missing on record or mismatched.
        $storedHash = trim((string) ($record['params_hash'] ?? $payload['params_hash'] ?? ''));
        if ($storedHash === '') {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} has no bound params_hash (failing closed)."];
        }
        if ($paramsHash !== null && ! hash_equals($storedHash, $paramsHash)) {
            return ['valid' => false, 'reason' => "Execution parameters do not match approval #{$record['id']} (params_hash mismatch)."];
        }

        return ['valid' => true, 'reason' => 'Approval verified.'];
    }

    /**
     * Validate a rollout-level approval before claiming it for a new rollout.
     * Enforces approval_type='rollout', exact plan_hash match, full device coverage,
     * requester binding, unexpired TTL, and unconsumed status.
     *
     * @param ?array<string,mixed> $record
     * @param list<int> $allDeviceIds
     * @return array{valid:bool,reason:string}
     */
    public static function validateRolloutApproval(
        ?array $record,
        int $projectId,
        int $templateId,
        array $allDeviceIds,
        string $planHash,
        int $actorUserId = 0,
        ?int $nowTs = null,
    ): array {
        if ($record === null) {
            return ['valid' => false, 'reason' => 'Rollout approval record not found.'];
        }
        $status = strtolower(trim((string) ($record['status'] ?? '')));
        if ($status !== 'approved') {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} is in '{$status}' state (must be 'approved' and unclaimed)."];
        }
        $approvalType = strtolower(trim((string) ($record['approval_type'] ?? self::TYPE_SINGLE)));
        if ($approvalType !== self::TYPE_ROLLOUT) {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} is not a rollout approval (approval_type='{$approvalType}')."];
        }
        if (! empty($record['rollout_id'])) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} is already claimed by rollout #{$record['rollout_id']}."];
        }
        if ((int) ($record['project_id'] ?? 0) !== $projectId) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} belongs to a different Semaphore project."];
        }
        if ((int) ($record['template_id'] ?? 0) !== $templateId) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} is for a different template."];
        }

        $expiresAt = trim((string) ($record['expires_at'] ?? ''));
        if ($expiresAt === '') {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} has no expiration timestamp (failing closed)."];
        }
        $expTs = strtotime($expiresAt);
        $now = $nowTs ?? time();
        if ($expTs === false || $expTs < $now) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} expired at {$expiresAt}."];
        }

        $requesterId = (int) ($record['requester_user_id'] ?? 0);
        if ($actorUserId > 0 && $requesterId > 0 && $actorUserId !== $requesterId) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} belongs to a different requester."];
        }

        $payload = is_array($record['payload'] ?? null) ? $record['payload'] : [];
        $storedPlanHash = trim((string) ($record['plan_hash'] ?? $payload['plan_hash'] ?? ''));
        if ($storedPlanHash === '' || $planHash === '' || ! hash_equals($storedPlanHash, $planHash)) {
            return ['valid' => false, 'reason' => "Rollout plan_hash does not match approval #{$record['id']}."];
        }

        $approvedIds = is_array($payload['device_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('intval', $payload['device_ids']), static fn (int $id): bool => $id > 0)))
            : [];
        if ($approvedIds === []) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} has an empty device scope (failing closed)."];
        }
        $reqIds = array_values(array_unique(array_filter(array_map('intval', $allDeviceIds), static fn (int $id): bool => $id > 0)));
        if ($reqIds === []) {
            return ['valid' => false, 'reason' => 'Rollout has no target devices.'];
        }
        $missing = array_values(array_diff($reqIds, $approvedIds));
        if ($missing !== []) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} does not cover device ID(s): ".implode(', ', $missing).'.'];
        }

        return ['valid' => true, 'reason' => 'Rollout approval verified.'];
    }

    /**
     * Validate an already-claimed rollout approval (`status='in_use'`) during wave execution.
     * Binds wave execution to the specific `rollout_id`, `plan_hash`, wave device subset,
     * requester, and rollout max duration TTL.
     *
     * @param ?array<string,mixed> $record
     * @param list<int> $waveDeviceIds
     * @return array{valid:bool,reason:string}
     */
    public static function validateClaimedRolloutApproval(
        ?array $record,
        int $rolloutId,
        int $projectId,
        int $templateId,
        array $waveDeviceIds,
        string $planHash,
        int $actorUserId = 0,
        ?int $nowTs = null,
    ): array {
        if ($record === null) {
            return ['valid' => false, 'reason' => 'Claimed rollout approval record not found.'];
        }
        $status = strtolower(trim((string) ($record['status'] ?? '')));
        if ($status !== 'in_use') {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} is in '{$status}' state (expected 'in_use' bound to rollout #{$rolloutId})."];
        }
        $approvalType = strtolower(trim((string) ($record['approval_type'] ?? self::TYPE_SINGLE)));
        if ($approvalType !== self::TYPE_ROLLOUT) {
            return ['valid' => false, 'reason' => "Approval #{$record['id']} is not a rollout approval."];
        }
        if ((int) ($record['rollout_id'] ?? 0) !== $rolloutId || $rolloutId <= 0) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} is bound to a different rollout."];
        }
        if ((int) ($record['project_id'] ?? 0) !== $projectId) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} belongs to a different Semaphore project."];
        }
        if ((int) ($record['template_id'] ?? 0) !== $templateId) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} is for a different template."];
        }

        $expiresAt = trim((string) ($record['expires_at'] ?? ''));
        if ($expiresAt === '') {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} has no expiration timestamp (failing closed)."];
        }
        $expTs = strtotime($expiresAt);
        $now = $nowTs ?? time();
        if ($expTs === false || $expTs < $now) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} exceeded maximum rollout duration (expired at {$expiresAt})."];
        }

        $requesterId = (int) ($record['requester_user_id'] ?? 0);
        if ($actorUserId > 0 && $requesterId > 0 && $actorUserId !== $requesterId) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} belongs to a different requester."];
        }

        $payload = is_array($record['payload'] ?? null) ? $record['payload'] : [];
        $storedPlanHash = trim((string) ($record['plan_hash'] ?? $payload['plan_hash'] ?? ''));
        if ($storedPlanHash === '' || $planHash === '' || ! hash_equals($storedPlanHash, $planHash)) {
            return ['valid' => false, 'reason' => "Rollout plan_hash mismatch for claimed approval #{$record['id']}."];
        }

        $approvedIds = is_array($payload['device_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('intval', $payload['device_ids']), static fn (int $id): bool => $id > 0)))
            : [];
        $waveIds = array_values(array_unique(array_filter(array_map('intval', $waveDeviceIds), static fn (int $id): bool => $id > 0)));
        if ($approvedIds === [] || $waveIds === []) {
            return ['valid' => false, 'reason' => "Rollout approval #{$record['id']} or wave has empty device scope."];
        }
        $missing = array_values(array_diff($waveIds, $approvedIds));
        if ($missing !== []) {
            return ['valid' => false, 'reason' => "Wave targets device ID(s) not covered by rollout approval #{$record['id']}: ".implode(', ', $missing).'.'];
        }

        return ['valid' => true, 'reason' => 'Claimed rollout approval verified.'];
    }

    /**
     * Atomically claim a rollout-level approval (`approved` -> `in_use`) when a rollout
     * is created, linking `rollout_id` and setting expiry from rollout start.
     *
     * @param list<int> $allDeviceIds
     */
    public function claimForRollout(
        int $approvalId,
        int $rolloutId,
        int $projectId,
        int $templateId,
        array $allDeviceIds,
        string $planHash,
        int $actorUserId = 0,
        ?int $nowTs = null,
    ): bool {
        if ($approvalId <= 0 || $rolloutId <= 0 || ! $this->ensureTable()) {
            return false;
        }
        $rec = $this->find($approvalId);
        $check = self::validateRolloutApproval($rec, $projectId, $templateId, $allDeviceIds, $planHash, $actorUserId, $nowTs);
        if (! $check['valid']) {
            return false;
        }

        $maxHours = max(1, min(720, (int) (function_exists('config') ? config('semaphore.rollout_approval_ttl_hours', 168) : 168)));
        $rolloutExpiry = gmdate('Y-m-d H:i:s', ($nowTs ?? time()) + ($maxHours * 3600));

        $affected = DB::table(self::TABLE)
            ->where('id', $approvalId)
            ->where('status', 'approved')
            ->where('approval_type', self::TYPE_ROLLOUT)
            ->whereNull('rollout_id')
            ->update([
                'status' => 'in_use',
                'rollout_id' => $rolloutId,
                'expires_at' => $rolloutExpiry,
                'updated_at' => now(),
            ]);

        return $affected === 1;
    }

    /** Permanently close a claimed rollout approval (`in_use` -> `executed`) when the rollout completes or aborts. */
    public function completeRolloutApproval(int $approvalId, int $rolloutId, string $finalStatus = 'executed'): void
    {
        if ($approvalId <= 0 || $rolloutId <= 0 || ! $this->ensureTable()) {
            return;
        }
        $safeStatus = in_array($finalStatus, ['executed', 'cancelled'], true) ? $finalStatus : 'executed';
        DB::table(self::TABLE)
            ->where('id', $approvalId)
            ->where('rollout_id', $rolloutId)
            ->where('status', 'in_use')
            ->update([
                'status' => $safeStatus,
                'updated_at' => now(),
            ]);
    }

    /**
     * Atomically claim an approved change request before triggering Semaphore so it cannot
     * be replayed by concurrent requests (#3).
     */
    public function claimApproved(
        int $id,
        int $projectId,
        int $templateId,
        array $deviceIds,
        int $actorUserId = 0,
        ?string $paramsHash = null,
    ): bool {
        if ($id <= 0 || ! $this->ensureTable()) {
            return false;
        }
        $rec = $this->find($id);
        $check = self::validateApprovedRecord($rec, $projectId, $templateId, $deviceIds, $actorUserId, $paramsHash);
        if (! $check['valid']) {
            return false;
        }

        $affected = DB::table(self::TABLE)
            ->where('id', $id)
            ->where('status', 'approved')
            ->update([
                'status' => 'executing',
                'updated_at' => now(),
            ]);

        return $affected === 1;
    }

    /** Release an atomically claimed approval back to 'approved' if Semaphore definitively rejected submission. */
    public function releaseClaim(int $id): void
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return;
        }
        DB::table(self::TABLE)
            ->where('id', $id)
            ->where('status', 'executing')
            ->update([
                'status' => 'approved',
                'updated_at' => now(),
            ]);
    }

    public function markExecuted(int $id, int $taskId): void
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $id)->whereIn('status', ['approved', 'executing'])->update([
            'status' => 'executed',
            'task_id' => $taskId,
            'updated_at' => now(),
        ]);
    }

    /**
     * Distinguish ServiceNow ticket format validation from live verification that the change
     * is approved, scheduled/implement, within its active change window, and authorized for
     * the target devices.
     *
     * @param list<string> $targetHostnames
     * @param ?callable(string,array<string,string>):array{status:int,body:string} $http Optional HTTP transport for testing
     * @return array{
     *   ticket:string,
     *   format_valid:bool,
     *   live_verification_performed:bool,
     *   verified:bool,
     *   approval:string,
     *   state:string,
     *   in_window:bool,
     *   devices_authorized:bool,
     *   reason:string
     * }
     */
    public static function verifyServiceNowTicket(
        string $changeTicket,
        array $targetHostnames = [],
        ?int $nowTs = null,
        ?callable $http = null,
        ?string $overrideUrl = null,
        ?string $overrideToken = null,
    ): array {
        $ticket = strtoupper(trim($changeTicket));
        $regex = function_exists('config')
            ? (string) config('semaphore.servicenow_ticket_regex', '/\ACHG[0-9]{6,10}\z/i')
            : '/\ACHG[0-9]{6,10}\z/i';
        $formatValid = $ticket !== '' && (bool) preg_match('/\A[A-Z0-9-]{3,40}\z/', $ticket) && (bool) @preg_match($regex, $ticket);
        if (! $formatValid) {
            return [
                'ticket' => $ticket,
                'format_valid' => false,
                'live_verification_performed' => false,
                'verified' => false,
                'approval' => 'unknown',
                'state' => 'unknown',
                'in_window' => false,
                'devices_authorized' => false,
                'reason' => "Ticket '{$ticket}' does not match required ServiceNow change format.",
            ];
        }

        $baseUrl = rtrim((string) ($overrideUrl ?? (function_exists('config') ? config('semaphore.servicenow_url', '') : '')), '/');
        $token = trim((string) ($overrideToken ?? (function_exists('config') ? config('semaphore.servicenow_token', '') : '')));
        if ($baseUrl === '' || $token === '') {
            return [
                'ticket' => $ticket,
                'format_valid' => true,
                'live_verification_performed' => false,
                'verified' => false,
                'approval' => 'unverified',
                'state' => 'unverified',
                'in_window' => false,
                'devices_authorized' => false,
                'reason' => 'Format is valid, but live ServiceNow verification is not configured (set SEMAPHORE_SERVICENOW_URL and SEMAPHORE_SERVICENOW_TOKEN).',
            ];
        }

        $allowHttp = function_exists('config') ? (bool) config('semaphore.allow_http', false) : false;
        try {
            $baseUrl = SemaphoreClient::validatedBaseUrl($baseUrl, $allowHttp);
        } catch (\Throwable $e) {
            return [
                'ticket' => $ticket,
                'format_valid' => true,
                'live_verification_performed' => false,
                'verified' => false,
                'approval' => 'invalid_url',
                'state' => 'invalid_url',
                'in_window' => false,
                'devices_authorized' => false,
                'reason' => 'ServiceNow URL rejected: '.$e->getMessage(),
            ];
        }

        $queryUrl = $baseUrl.'/api/now/table/change_request?'.http_build_query([
            'sysparm_query' => 'number='.$ticket,
            'sysparm_fields' => 'sys_id,number,approval,state,start_date,end_date,cmdb_ci,short_description,u_affected_devices',
            'sysparm_display_value' => 'true',
            'sysparm_limit' => '1',
        ]);

        if ($http !== null) {
            $resp = $http($queryUrl, ['Authorization' => "Bearer {$token}"]);
        } else {
            try {
                $r = Http::acceptJson()->withToken($token)->withOptions(['allow_redirects' => false])->timeout(8)->get($queryUrl);
                $resp = ['status' => $r->status(), 'body' => (string) $r->body()];
            } catch (\Throwable) {
                $resp = ['status' => 0, 'body' => ''];
            }
        }

        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            return [
                'ticket' => $ticket,
                'format_valid' => true,
                'live_verification_performed' => true,
                'verified' => false,
                'approval' => 'unavailable',
                'state' => 'unavailable',
                'in_window' => false,
                'devices_authorized' => false,
                'reason' => "ServiceNow API unavailable (HTTP {$resp['status']}) — failing closed.",
            ];
        }

        $decoded = json_decode($resp['body'], true);
        $rec = is_array($decoded['result'] ?? null) ? ($decoded['result'][0] ?? null) : null;
        if (! is_array($rec)) {
            return [
                'ticket' => $ticket,
                'format_valid' => true,
                'live_verification_performed' => true,
                'verified' => false,
                'approval' => 'not_found',
                'state' => 'not_found',
                'in_window' => false,
                'devices_authorized' => false,
                'reason' => "Change ticket '{$ticket}' was not found in ServiceNow.",
            ];
        }

        $approval = strtolower(trim((string) ($rec['approval'] ?? '')));
        $state = strtolower(trim((string) ($rec['state'] ?? '')));
        $isApproved = $approval === 'approved';
        $isScheduled = in_array($state, ['-2', '-1', 'scheduled', 'implement'], true);

        $ts = $nowTs ?? time();
        $startRaw = trim((string) ($rec['start_date'] ?? ''));
        $endRaw = trim((string) ($rec['end_date'] ?? ''));
        $inWindow = true;
        if ($startRaw !== '' && ($sTs = strtotime($startRaw)) !== false && $ts < $sTs) {
            $inWindow = false;
        }
        if ($endRaw !== '' && ($eTs = strtotime($endRaw)) !== false && $ts > $eTs) {
            $inWindow = false;
        }

        // Verify target devices are authorized by the change ticket when CI scope is specified
        $ciScope = strtolower(trim(implode(' ', [
            is_array($rec['cmdb_ci'] ?? null) ? (string) ($rec['cmdb_ci']['display_value'] ?? '') : (string) ($rec['cmdb_ci'] ?? ''),
            (string) ($rec['u_affected_devices'] ?? ''),
        ])));
        $devicesAuthorized = true;
        $unauthorized = [];
        if ($ciScope !== '' && $targetHostnames !== []) {
            foreach ($targetHostnames as $hn) {
                $cleanHn = strtolower(trim($hn));
                if ($cleanHn !== '' && ! str_contains($ciScope, $cleanHn)) {
                    $devicesAuthorized = false;
                    $unauthorized[] = $hn;
                }
            }
        }

        $reasons = [];
        if (! $isApproved) {
            $reasons[] = "approval is '{$approval}' (must be 'approved')";
        }
        if (! $isScheduled) {
            $reasons[] = "state is '{$state}' (must be Scheduled or Implement)";
        }
        if (! $inWindow) {
            $reasons[] = "current time is outside scheduled window ({$startRaw} to {$endRaw})";
        }
        if (! $devicesAuthorized) {
            $reasons[] = 'target device(s) not listed in change CI scope: '.implode(', ', $unauthorized);
        }

        $verified = $isApproved && $isScheduled && $inWindow && $devicesAuthorized;

        return [
            'ticket' => $ticket,
            'format_valid' => true,
            'live_verification_performed' => true,
            'verified' => $verified,
            'approval' => $approval ?: 'unknown',
            'state' => $state ?: 'unknown',
            'in_window' => $inWindow,
            'devices_authorized' => $devicesAuthorized,
            'reason' => $verified
                ? "ServiceNow change {$ticket} is approved, active in window, and authorized for target devices."
                : "ServiceNow verification failed for {$ticket}: ".implode('; ', $reasons).'.',
        ];
    }

    /**
     * Optionally post an execution summary work note back to ServiceNow Change Management.
     */
    public function notifyServiceNow(string $changeTicket, string $summary): bool
    {
        $baseUrl = rtrim((string) config('semaphore.servicenow_url', ''), '/');
        $token = trim((string) config('semaphore.servicenow_token', ''));
        if ($baseUrl === '' || $token === '' || $changeTicket === '' || ! class_exists(Http::class)) {
            return false;
        }
        try {
            $http = Http::acceptJson()->withToken($token)->timeout(8);
            $lookup = $http->get($baseUrl.'/api/now/table/change_request', [
                'sysparm_query' => 'number='.$changeTicket,
                'sysparm_fields' => 'sys_id,number',
                'sysparm_limit' => 1,
            ]);
            if (! $lookup->successful()) {
                return false;
            }
            $sysId = (string) ($lookup->json('result.0.sys_id') ?? '');
            if ($sysId === '') {
                return false;
            }
            $patch = $http->patch($baseUrl."/api/now/table/change_request/{$sysId}", [
                'work_notes' => $summary,
            ]);

            return $patch->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string,mixed> */
    private function hydrate(object $row): array
    {
        $approvals = is_string($row->approvals_json ?? null) ? json_decode($row->approvals_json, true) : [];
        $payload = is_string($row->payload_json ?? null) ? json_decode($row->payload_json, true) : [];

        return [
            'id' => (int) ($row->id ?? 0),
            'project_id' => (int) ($row->project_id ?? 0),
            'template_id' => (int) ($row->template_id ?? 0),
            'template_name' => (string) ($row->template_name ?? ''),
            'risk_level' => (string) ($row->risk_level ?? 'high'),
            'change_ticket' => isset($row->change_ticket) ? (string) $row->change_ticket : null,
            'requester_user_id' => (int) ($row->requester_user_id ?? 0),
            'requester_username' => (string) ($row->requester_username ?? ''),
            'required_approvals' => (int) ($row->required_approvals ?? 1),
            'approvals' => is_array($approvals) ? $approvals : [],
            'status' => (string) ($row->status ?? 'pending'),
            'approval_type' => isset($row->approval_type) && (string) $row->approval_type !== '' ? (string) $row->approval_type : (string) ($payload['approval_type'] ?? self::TYPE_SINGLE),
            'target_summary' => (string) ($row->target_summary ?? ''),
            'payload' => is_array($payload) ? $payload : [],
            'params_hash' => isset($row->params_hash) ? (string) $row->params_hash : (string) ($payload['params_hash'] ?? ''),
            'plan_hash' => isset($row->plan_hash) && (string) $row->plan_hash !== '' ? (string) $row->plan_hash : (isset($payload['plan_hash']) ? (string) $payload['plan_hash'] : null),
            'expires_at' => isset($row->expires_at) ? (string) $row->expires_at : null,
            'decision_note' => isset($row->decision_note) ? (string) $row->decision_note : null,
            'task_id' => isset($row->task_id) ? (int) $row->task_id : null,
            'rollout_id' => isset($row->rollout_id) ? (int) $row->rollout_id : null,
            'created_at' => (string) ($row->created_at ?? ''),
        ];
    }
}
