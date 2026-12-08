<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;

/**
 * Cross-Plugin LibreNMS Ecosystem Integration (Section 5):
 * Connects LibreNMS Semaphore with sibling plugins:
 *   - librenms-graylog  (check new errors after configuration changes)
 *   - librenms-akvorado (validate traffic recovery after maintenance)
 *   - librenms-nautobot (retrieve intended configuration & device roles)
 *   - librenms-webssh   (manual investigation & emergency recovery)
 *   - librenms-mtr      (verify network connectivity after changes)
 *   - librenms-ai       (investigate incidents & propose predefined remediations — NEVER autonomous execution)
 *   - Oxidized          (configuration backup & comparison)
 *   - ServiceNow        (change authorization & audit evidence)
 */
class PluginEcosystemService
{
    /** @var ?callable(string,string,array<string,mixed>):array{status:int,body:string} */
    private $http;

    /**
     * @param ?callable(string,string,array<string,mixed>):array{status:int,body:string} $http
     */
    public function __construct(?callable $http = null)
    {
        $this->http = $http;
    }

    /**
     * Build contextual cross-plugin verification & recovery links for a device and optional task window.
     *
     * @param array{device_id:int,hostname:string,ip?:?string} $device
     * @param ?array{started_at?:?string,finished_at?:?string,task_id?:int} $taskWindow
     * @param ?callable(string):bool $routeExists Optional route-existence checker for testing
     * @return list<array{plugin:string,label:string,purpose:string,url:string,available:bool}>
     */
    public static function buildDeviceLinks(
        array $device,
        ?array $taskWindow = null,
        ?callable $routeExists = null,
    ): array {
        $devId = (int) ($device['device_id'] ?? 0);
        $hostname = trim((string) ($device['hostname'] ?? ''));
        $ip = trim((string) ($device['ip'] ?? '')) ?: $hostname;
        $hasRoute = $routeExists ?? static fn (string $name): bool => class_exists(Route::class) && Route::has($name);

        $fromTs = ! empty($taskWindow['started_at']) ? (string) $taskWindow['started_at'] : '';
        $toTs = ! empty($taskWindow['finished_at']) ? (string) $taskWindow['finished_at'] : '';

        $links = [];

        // 1. librenms-graylog: check new errors after configuration changes
        $graylogAvail = $hasRoute('device.graylog') || $hasRoute('graylog.index');
        $graylogQuery = http_build_query(array_filter(['from' => $fromTs, 'to' => $toTs]));
        $links[] = [
            'plugin' => 'librenms-graylog',
            'label' => 'Graylog Errors',
            'purpose' => 'Check new syslog errors after configuration changes',
            'url' => "/device/{$devId}/tab=logs/section=graylog".($graylogQuery !== '' ? "?{$graylogQuery}" : ''),
            'available' => $graylogAvail,
        ];

        // 2. librenms-akvorado: validate traffic recovery after maintenance
        $akvAvail = $hasRoute('device.akvorado') || $hasRoute('akvorado.index');
        $links[] = [
            'plugin' => 'librenms-akvorado',
            'label' => 'Akvorado Traffic',
            'purpose' => 'Validate traffic flow recovery after maintenance',
            'url' => "/device/{$devId}/tab=akvorado",
            'available' => $akvAvail,
        ];

        // 3. librenms-nautobot: intended configuration & device roles
        $nbUrl = function_exists('config') ? rtrim(trim((string) config('semaphore.nautobot_url', '')), '/') : '';
        $nbAvail = $nbUrl !== '' || $hasRoute('device.nautobot') || $hasRoute('nautobot.index');
        $links[] = [
            'plugin' => 'librenms-nautobot',
            'label' => 'Nautobot SoT',
            'purpose' => 'View intended configuration, role, and site context',
            'url' => $nbUrl !== '' ? "{$nbUrl}/dcim/devices/?q=".rawurlencode($hostname) : "/device/{$devId}/tab=nautobot",
            'available' => $nbAvail,
        ];

        // 4. librenms-webssh: manual investigation & emergency recovery
        $sshAvail = $hasRoute('device.webssh') || $hasRoute('webssh.index');
        $links[] = [
            'plugin' => 'librenms-webssh',
            'label' => 'WebSSH Console',
            'purpose' => 'Manual investigation and emergency CLI recovery',
            'url' => "/device/{$devId}/tab=webssh",
            'available' => $sshAvail,
        ];

        // 5. librenms-mtr: verify network connectivity after changes
        $mtrAvail = $hasRoute('device.mtr') || $hasRoute('mtr.index');
        $links[] = [
            'plugin' => 'librenms-mtr',
            'label' => 'MTR Trace',
            'purpose' => 'Verify end-to-end network reachability and latency after changes',
            'url' => "/device/{$devId}/tab=mtr?target=".rawurlencode($ip),
            'available' => $mtrAvail,
        ];

        // 6. librenms-ai: incident investigation & remediation recommendation
        $aiAvail = $hasRoute('device.ai') || $hasRoute('ai.index');
        $links[] = [
            'plugin' => 'librenms-ai',
            'label' => 'LibreNMS AI',
            'purpose' => 'Investigate incident context and recommend approved remediation',
            'url' => "/device/{$devId}/tab=ai",
            'available' => $aiAvail,
        ];

        return $links;
    }

    /**
     * Validate and build a Human-in-the-Loop AI Remediation Proposal (Section 5).
     *
     * SECURITY INVARIANT:
     *   AI may ONLY recommend a predefined, allowlisted Semaphore template and prepare its
     *   parameters. It NEVER executes disruptive changes autonomously — every proposal MUST
     *   pass through explicit human approval (`ChangeApprovalService`) before execution.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $template Resolved Semaphore template metadata
     * @param array<string,mixed> $policy Effective template policy from TemplatePolicyService
     * @param list<int> $authorizedDeviceIds
     * @return array{
     *   proposal_type:string,
     *   autonomous_execution_allowed:false,
     *   requires_human_approval:true,
     *   project_id:int,
     *   template_id:int,
     *   template_name:string,
     *   risk:string,
     *   device_ids:list<int>,
     *   rationale:string,
     *   evidence_sources:list<string>,
     *   prepared_params:array<string,mixed>
     * }
     */
    public static function buildAiRemediationProposal(
        array $input,
        int $projectId,
        array $template,
        array $policy,
        array $authorizedDeviceIds,
    ): array {
        $tplId = (int) ($template['id'] ?? 0);
        if ($tplId <= 0 || ! SemaphorePolicy::isTemplateAllowed($tplId)) {
            throw new InvalidArgumentException('AI remediation proposal must reference a predefined allowlisted Semaphore template.');
        }
        if ($authorizedDeviceIds === []) {
            throw new InvalidArgumentException('At least one authorized target device is required.');
        }

        $rationale = trim((string) ($input['rationale'] ?? ''));
        if ($rationale === '') {
            throw new InvalidArgumentException('AI remediation proposal must include an incident rationale.');
        }

        $rawSources = is_array($input['evidence_sources'] ?? null) ? $input['evidence_sources'] : [];
        $validSources = ['librenms-ai', 'librenms-graylog', 'librenms-akvorado', 'librenms-nautobot', 'librenms-mtr', 'librenms-webssh', 'oxidized', 'librenms-alerts'];
        $sources = [];
        foreach ($rawSources as $s) {
            $k = strtolower(trim((string) $s));
            if (in_array($k, $validSources, true)) {
                $sources[$k] = true;
            }
        }
        if ($sources === []) {
            $sources['librenms-ai'] = true;
        }

        $prepared = [
            'dry_run' => ! empty($input['dry_run']),
            'tags' => SemaphorePolicy::validateTags(is_string($input['tags'] ?? null) ? $input['tags'] : null),
            'skip_tags' => SemaphorePolicy::validateTags(is_string($input['skip_tags'] ?? null) ? $input['skip_tags'] : null),
            'git_branch' => SemaphorePolicy::validateGitBranch(is_string($input['git_branch'] ?? null) ? $input['git_branch'] : null),
            'maintenance_minutes' => SemaphorePolicy::validateMaintenanceMinutes($input['maintenance_minutes'] ?? 0),
            'change_ticket' => trim((string) ($input['change_ticket'] ?? '')),
            'survey' => is_array($input['survey'] ?? null) ? $input['survey'] : [],
        ];

        return [
            'proposal_type' => 'ai_remediation',
            'autonomous_execution_allowed' => false,
            'requires_human_approval' => true,
            'project_id' => $projectId,
            'template_id' => $tplId,
            'template_name' => (string) ($template['name'] ?? "Template #{$tplId}"),
            'risk' => (string) ($policy['risk'] ?? TemplatePolicyService::RISK_MEDIUM),
            'device_ids' => array_values(array_unique($authorizedDeviceIds)),
            'rationale' => substr($rationale, 0, 1000),
            'evidence_sources' => array_keys($sources),
            'prepared_params' => $prepared,
        ];
    }

    /**
     * Fetch intended device role, site, platform, and config context from Nautobot REST API
     * (when SEMAPHORE_NAUTOBOT_URL & SEMAPHORE_NAUTOBOT_TOKEN are configured).
     *
     * @return ?array{name:string,role:string,site:string,platform:string,status:string,config_context:array<string,mixed>}
     */
    public function fetchNautobotContext(string $hostname): ?array
    {
        $base = function_exists('config') ? rtrim(trim((string) config('semaphore.nautobot_url', '')), '/') : '';
        $token = function_exists('config') ? trim((string) config('semaphore.nautobot_token', '')) : '';
        if ($base === '' || $token === '' || trim($hostname) === '') {
            return null;
        }

        $url = $base.'/api/dcim/devices/?name='.rawurlencode(trim($hostname));
        $res = $this->request('GET', $url, ['Authorization' => "Token {$token}"]);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return null;
        }
        $decoded = json_decode($res['body'], true);
        $first = is_array($decoded['results'] ?? null) ? ($decoded['results'][0] ?? null) : null;
        if (! is_array($first)) {
            return null;
        }

        return [
            'name' => (string) ($first['name'] ?? $hostname),
            'role' => (string) ($first['role']['name'] ?? $first['device_role']['name'] ?? ''),
            'site' => (string) ($first['location']['name'] ?? $first['site']['name'] ?? ''),
            'platform' => (string) ($first['platform']['name'] ?? ''),
            'status' => (string) ($first['status']['name'] ?? $first['status']['value'] ?? ''),
            'config_context' => is_array($first['config_context'] ?? null) ? $first['config_context'] : [],
        ];
    }

    /**
     * Assemble a unified Incident Evidence Bundle for a completed Semaphore task (Section 5).
     *
     * @param array<string,mixed> $runRecord
     * @param array<string,mixed> $structuredResults
     * @param list<array{device_id:int,hostname:string,ip?:?string}> $devices
     * @return array<string,mixed>
     */
    public static function buildIncidentEvidenceBundle(
        array $runRecord,
        array $structuredResults,
        array $devices,
        ?callable $routeExists = null,
    ): array {
        $window = [
            'task_id' => (int) ($runRecord['task_id'] ?? 0),
            'started_at' => (string) ($runRecord['created_at'] ?? ''),
            'finished_at' => gmdate('c'),
        ];

        $deviceEvidence = [];
        foreach ($devices as $dev) {
            $deviceEvidence[] = [
                'device_id' => (int) $dev['device_id'],
                'hostname' => (string) $dev['hostname'],
                'plugin_links' => self::buildDeviceLinks($dev, $window, $routeExists),
            ];
        }

        return [
            'run_uuid' => $runRecord['run_uuid'] ?? null,
            'project_id' => (int) ($runRecord['project_id'] ?? 0),
            'task_id' => $runRecord['task_id'] ?? null,
            'template_id' => (int) ($runRecord['template_id'] ?? 0),
            'requested_by' => (string) ($runRecord['username'] ?? ''),
            'git_ref' => $runRecord['git_ref'] ?? null,
            'change_ticket' => $runRecord['change_ticket'] ?? null,
            'approval_state' => (string) ($runRecord['approval_state'] ?? 'not_required'),
            'execution_status' => (string) ($runRecord['status'] ?? ''),
            'validation_state' => (string) ($runRecord['validation_state'] ?? 'not_run'),
            'validation_result' => $runRecord['validation_result'] ?? null,
            'device_results' => $structuredResults,
            'oxidized_revisions' => $runRecord['oxidized_revisions'] ?? null,
            'ecosystem_links' => $deviceEvidence,
            'generated_at' => gmdate('c'),
        ];
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string}
     */
    private function request(string $method, string $url, array $headers = []): array
    {
        if ($this->http !== null) {
            return ($this->http)($method, $url, $headers);
        }
        try {
            $req = Http::timeout(5)->acceptJson()->withHeaders($headers);
            $ca = function_exists('config') ? trim((string) config('semaphore.ca_bundle', '')) : '';
            if ($ca !== '' && is_file($ca)) {
                $req = $req->withOptions(['verify' => $ca]);
            }
            $resp = $req->get($url);

            return ['status' => $resp->status(), 'body' => (string) $resp->body()];
        } catch (\Throwable) {
            return ['status' => 0, 'body' => ''];
        }
    }
}
