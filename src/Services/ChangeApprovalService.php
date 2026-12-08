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

    private static bool $tableChecked = false;

    public function ensureTable(): bool
    {
        if (self::$tableChecked) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                Schema::create(self::TABLE, static function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->unsignedInteger('project_id');
                    $table->unsignedInteger('template_id');
                    $table->string('template_name', 160)->default('');
                    $table->string('risk_level', 16)->default('high');
                    $table->string('change_ticket', 64)->nullable();
                    $table->unsignedBigInteger('requester_user_id')->default(0);
                    $table->string('requester_username', 100)->default('');
                    $table->unsignedInteger('required_approvals')->default(1);
                    $table->json('approvals_json')->nullable();
                    $table->string('status', 24)->default('pending');
                    $table->string('target_summary', 255)->default('');
                    $table->json('payload_json')->nullable();
                    $table->string('decision_note', 255)->nullable();
                    $table->unsignedBigInteger('task_id')->nullable();
                    $table->timestamps();

                    $table->index(['project_id', 'status'], 'semaphore_approvals_proj_status_idx');
                    $table->index('requester_user_id', 'semaphore_approvals_req_idx');
                });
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

    /** @param array<string,mixed> $data @return array<string,mixed> */
    public function createRequest(array $data): array
    {
        if (! $this->ensureTable()) {
            throw new RuntimeException('Approvals table is unavailable.');
        }
        $risk = strtolower((string) ($data['risk_level'] ?? 'high'));
        $reqCount = max(1, (int) ($data['required_approvals'] ?? ($risk === 'critical' ? 2 : 1)));
        $now = now();

        $id = (int) DB::table(self::TABLE)->insertGetId([
            'project_id' => (int) $data['project_id'],
            'template_id' => (int) $data['template_id'],
            'template_name' => substr((string) ($data['template_name'] ?? ''), 0, 160),
            'risk_level' => substr($risk, 0, 16),
            'change_ticket' => ! empty($data['change_ticket']) ? substr((string) $data['change_ticket'], 0, 64) : null,
            'requester_user_id' => (int) ($data['requester_user_id'] ?? 0),
            'requester_username' => substr((string) ($data['requester_username'] ?? ''), 0, 100),
            'required_approvals' => $reqCount,
            'approvals_json' => json_encode([]),
            'status' => 'pending',
            'target_summary' => substr((string) ($data['target_summary'] ?? ''), 0, 255),
            'payload_json' => json_encode($data['payload'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($id) ?? ($data + ['id' => $id, 'status' => 'pending']);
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

    /** @return array<string,mixed> */
    public function approve(int $id, int $approverUserId, string $approverUsername, ?string $note = null): array
    {
        $rec = $this->find($id);
        if ($rec === null) {
            throw new RuntimeException("Change approval request #{$id} not found.");
        }
        $next = self::applyApprovalVote($rec, $approverUserId, $approverUsername);

        DB::table(self::TABLE)->where('id', $id)->update([
            'status' => $next['status'],
            'approvals_json' => json_encode($next['approvals']),
            'decision_note' => $note !== null ? substr(trim($note), 0, 255) : $rec['decision_note'],
            'updated_at' => now(),
        ]);

        return $this->find($id) ?? $rec;
    }

    /** @return array<string,mixed> */
    public function reject(int $id, string $approverUsername, ?string $note = null): array
    {
        $rec = $this->find($id);
        if ($rec === null) {
            throw new RuntimeException("Change approval request #{$id} not found.");
        }
        if ($rec['status'] !== 'pending') {
            throw new InvalidArgumentException('Only pending change requests can be rejected.');
        }

        DB::table(self::TABLE)->where('id', $id)->update([
            'status' => 'rejected',
            'decision_note' => substr("Rejected by {$approverUsername}".($note ? ": {$note}" : ''), 0, 255),
            'updated_at' => now(),
        ]);

        return $this->find($id) ?? $rec;
    }

    public function markExecuted(int $id, int $taskId): void
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $id)->update([
            'status' => 'executed',
            'task_id' => $taskId,
            'updated_at' => now(),
        ]);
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
            'target_summary' => (string) ($row->target_summary ?? ''),
            'payload' => is_array($payload) ? $payload : [],
            'decision_note' => isset($row->decision_note) ? (string) $row->decision_note : null,
            'task_id' => isset($row->task_id) ? (int) $row->task_id : null,
            'created_at' => (string) ($row->created_at ?? ''),
        ];
    }
}
