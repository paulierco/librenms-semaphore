<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Queued outbound notifications (webhook + optional email via LibreNMS mail settings).
 *
 * Notifications are NEVER sent synchronously inside web requests or execution paths.
 * Callers enqueue sanitized event rows into `semaphore_notifications`, and
 * `semaphore:rollout-tick` delivers them with a 5s timeout, HMAC-SHA256 signing,
 * HTTPS enforcement (unless `SEMAPHORE_ALLOW_HTTP`), and 3 retries with backoff.
 */
final class NotificationService
{
    public const TABLE = 'semaphore_notifications';

    public const EVENTS = [
        'approval_requested' => 'Approval requested',
        'approval_decided' => 'Approval decided (approved/rejected)',
        'run_failed' => 'Run failed',
        'change_impact_failed' => 'Change impact validation failed',
        'rollout_paused' => 'Rollout paused',
        'rollout_completed' => 'Rollout completed',
        'run_lost' => 'Run marked lost',
    ];

    public const FORMATS = [
        'generic' => 'Generic JSON',
        'slack' => 'Slack',
        'teams' => 'Microsoft Teams',
    ];

    public const TIMEOUT_SECONDS = 5;
    public const MAX_RETRIES = 3;
    public const MAX_ATTEMPTS = 4; // 1 initial attempt + 3 retries
    public const BACKOFF_SECONDS = [30, 120, 300];
    public const MAX_DETAIL_LENGTH = 200;
    public const MAX_TARGETS = 50;

    /** @var ?callable(string,string,string):bool Optional mail sender override for tests */
    private $mailSender;

    /** @param ?callable(string,string,string):bool $mailSender */
    public function __construct(?callable $mailSender = null)
    {
        $this->mailSender = $mailSender;
    }

    /**
     * Validate webhook URL: HTTPS required unless `$allowHttp` is true.
     */
    public static function validateWebhookUrl(string $url, bool $allowHttp = false): string
    {
        $trimmed = rtrim(trim($url), '/');
        if ($trimmed === '') {
            return '';
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            throw new InvalidArgumentException('Notification webhook URL is invalid.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''));
        if ($host === '') {
            throw new InvalidArgumentException('Notification webhook URL must include a host.');
        }
        if (! empty($parts['user']) || ! empty($parts['pass'])) {
            throw new InvalidArgumentException('Notification webhook URL must not embed credentials.');
        }
        if ($scheme !== 'https' && ! ($allowHttp && $scheme === 'http')) {
            throw new InvalidArgumentException(
                $allowHttp
                    ? 'Notification webhook URL must use http:// or https://.'
                    : 'Notification webhook URL must use https:// (enable Allow plain HTTP only for internal HTTP endpoints).'
            );
        }

        return $trimmed;
    }

    /**
     * Normalize payload format preset.
     */
    public static function normalizeFormat(string $format): string
    {
        $f = strtolower(trim($format));

        return array_key_exists($f, self::FORMATS) ? $f : 'generic';
    }

    /**
     * Parse and validate comma/semicolon separated email recipients.
     *
     * @return list<string>
     */
    public static function parseRecipients(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[,;\s]+/', trim($raw)) ?: [] as $candidate) {
            $email = trim($candidate);
            if ($email === '') {
                continue;
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $out[strtolower($email)] = $email;
            }
        }

        return array_values($out);
    }

    /**
     * Parse comma-separated event keys against the allow-list.
     *
     * @return list<string>
     */
    public static function parseEnabledEvents(string $raw): array
    {
        $enabled = [];
        foreach (explode(',', $raw) as $item) {
            $key = strtolower(trim($item));
            if ($key !== '' && array_key_exists($key, self::EVENTS)) {
                $enabled[$key] = true;
            }
        }

        return array_keys($enabled);
    }

    public static function isEventEnabled(string $event): bool
    {
        $raw = (string) (function_exists('config') ? config('semaphore.notifications_events', '') : '');

        return in_array($event, self::parseEnabledEvents($raw), true);
    }

    /**
     * Return a masked representation of a webhook URL safe for the Settings UI
     * (never exposes path tokens or query parameters).
     */
    public static function maskWebhookUrl(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }
        $parts = parse_url($trimmed);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '••••';
        }
        $origin = strtolower((string) $parts['scheme']).'://'.(string) $parts['host'];
        if (! empty($parts['port'])) {
            $origin .= ':'.(int) $parts['port'];
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && $path !== '/') {
            return $origin.'/…/••••';
        }

        return $origin;
    }

    /**
     * Return only the webhook hostname for Diagnostics (never path, query, or scheme credentials).
     */
    public static function webhookHost(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }
        $host = parse_url($trimmed, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /**
     * Compute HMAC-SHA256 signature header value (`sha256=<hex>`) over `<timestamp>.<body>`.
     */
    public static function signBody(string $body, string $secret, int $timestamp): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * Build a strictly allow-listed, redacted notification payload.
     * Never includes survey values, secrets, tokens, or task output.
     *
     * @param array<string,mixed> $context
     * @return array{event:string,time:string,template:string,targets:list<string>,actor:string,status:string,url:string,detail:string}
     */
    public static function buildPayload(string $event, array $context = [], ?int $nowTs = null): array
    {
        $ts = $nowTs ?? time();
        $targets = [];
        if (isset($context['targets']) && is_array($context['targets'])) {
            foreach ($context['targets'] as $t) {
                $host = trim((string) $t);
                if ($host !== '' && ! isset($targets[$host])) {
                    $targets[$host] = substr($host, 0, 128);
                    if (count($targets) >= self::MAX_TARGETS) {
                        break;
                    }
                }
            }
        }

        $url = trim((string) ($context['url'] ?? ''));
        if ($url !== '' && ! preg_match('/\A(?:https?:\/\/|\/)/i', $url)) {
            $url = '';
        }

        $detail = self::sanitizeDetail((string) ($context['detail'] ?? ''));

        return [
            'event' => substr(trim($event), 0, 64),
            'time' => gmdate('c', $ts),
            'template' => substr(trim((string) ($context['template'] ?? '')), 0, 160),
            'targets' => array_values($targets),
            'actor' => substr(trim((string) ($context['actor'] ?? '')), 0, 80),
            'status' => substr(trim((string) ($context['status'] ?? '')), 0, 40),
            'url' => substr($url, 0, 500),
            'detail' => $detail,
        ];
    }

    /**
     * Redact sensitive patterns and clamp detail text to MAX_DETAIL_LENGTH (200 chars).
     */
    public static function sanitizeDetail(string $raw): string
    {
        $clean = trim((string) preg_replace('/[\r\n\t]+/', ' ', $raw));
        if ($clean === '') {
            return '';
        }
        if (class_exists(SemaphorePolicy::class)) {
            $clean = SemaphorePolicy::redactSensitiveOutput($clean);
        }
        $clean = (string) preg_replace('/\b(bearer\s+)[A-Za-z0-9._\-+=]+/i', '$1[REDACTED]', $clean);
        $clean = (string) preg_replace('/\b(token|secret|password|apikey|api_key)\s*[:=]\s*\S+/i', '$1=[REDACTED]', $clean);

        if (function_exists('mb_substr')) {
            return mb_substr($clean, 0, self::MAX_DETAIL_LENGTH);
        }

        return substr($clean, 0, self::MAX_DETAIL_LENGTH);
    }

    /**
     * Format JSON body according to selected webhook preset.
     *
     * @param array<string,mixed> $payload
     */
    public static function formatWebhookBody(array $payload, string $format = 'generic'): string
    {
        $preset = self::normalizeFormat($format);
        $summary = self::formatSummaryLine($payload);
        $url = (string) ($payload['url'] ?? '');

        if ($preset === 'slack') {
            $text = $summary.($url !== '' ? "\n<{$url}|Open in LibreNMS>" : '');

            return (string) json_encode(['text' => $text], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        if ($preset === 'teams') {
            $card = [
                '@type' => 'MessageCard',
                '@context' => 'https://schema.org/extensions',
                'summary' => $summary,
                'title' => 'LibreNMS Semaphore: '.(string) ($payload['event'] ?? 'notification'),
                'text' => $summary,
            ];
            if ($url !== '' && preg_match('/\Ahttps?:\/\//i', $url)) {
                $card['potentialAction'] = [[
                    '@type' => 'OpenUri',
                    'name' => 'Open in LibreNMS',
                    'targets' => [['os' => 'default', 'uri' => $url]],
                ]];
            }

            return (string) json_encode($card, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string,mixed> $payload
     */
    public static function formatSummaryLine(array $payload): string
    {
        $bits = ['['.(string) ($payload['event'] ?? 'event').']'];
        if (! empty($payload['template'])) {
            $bits[] = (string) $payload['template'];
        }
        if (! empty($payload['status'])) {
            $bits[] = 'status='.$payload['status'];
        }
        if (! empty($payload['targets']) && is_array($payload['targets'])) {
            $targets = $payload['targets'];
            $shown = array_slice($targets, 0, 5);
            $suffix = count($targets) > 5 ? ' (+'.(count($targets) - 5).' more)' : '';
            $bits[] = 'targets='.implode(',', $shown).$suffix;
        }
        if (! empty($payload['actor'])) {
            $bits[] = 'by='.$payload['actor'];
        }
        if (! empty($payload['detail'])) {
            $bits[] = (string) $payload['detail'];
        }

        return implode(' | ', $bits);
    }

    /**
     * Non-blocking enqueue into `semaphore_notifications`.
     * Returns number of channel rows queued (0 if disabled, unconfigured, or table missing).
     *
     * @param array<string,mixed> $context
     */
    public function enqueue(string $event, array $context = [], bool $forceTest = false, ?int $nowTs = null): int
    {
        try {
            if (! $forceTest && ! self::isEventEnabled($event)) {
                return 0;
            }
            if (! Schema::hasTable(self::TABLE)) {
                return 0;
            }

            $webhookUrl = trim((string) (function_exists('config') ? config('semaphore.notifications_webhook_url', '') : ''));
            $recipients = self::parseRecipients((string) (function_exists('config') ? config('semaphore.notifications_email_recipients', '') : ''));

            $channels = [];
            if ($webhookUrl !== '') {
                $channels[] = 'webhook';
            }
            if ($recipients !== []) {
                $channels[] = 'email';
            }
            if ($channels === []) {
                return 0;
            }

            $ts = $nowTs ?? time();
            $nowStr = gmdate('Y-m-d H:i:s', $ts);
            $payload = self::buildPayload($event, $context, $ts);
            $payloadJson = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $count = 0;
            foreach ($channels as $channel) {
                DB::table(self::TABLE)->insert([
                    'event' => $payload['event'],
                    'channel' => $channel,
                    'status' => 'pending',
                    'attempts' => 0,
                    'max_attempts' => self::MAX_ATTEMPTS,
                    'next_attempt_at' => $nowStr,
                    'payload_json' => $payloadJson,
                    'http_status' => null,
                    'last_error' => null,
                    'sent_at' => null,
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ]);
                $count++;
            }

            return $count;
        } catch (\Throwable $e) {
            Log::warning('Semaphore notification enqueue failed', [
                'event' => $event,
                'exception' => get_class($e),
            ]);

            return 0;
        }
    }

    /**
     * Convenience helper that never throws from callers.
     *
     * @param array<string,mixed> $context
     */
    public static function queueEvent(string $event, array $context = []): void
    {
        try {
            (new self())->enqueue($event, $context);
        } catch (\Throwable) {
        }
    }

    /**
     * Deliver due pending notifications (called from `semaphore:rollout-tick`).
     *
     * @return array{checked:int,sent:int,retried:int,failed:int,errors:list<string>}
     */
    public function deliverPending(int $limit = 20, ?int $nowTs = null): array
    {
        $summary = ['checked' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0, 'errors' => []];
        try {
            if (! Schema::hasTable(self::TABLE)) {
                return $summary;
            }
        } catch (\Throwable) {
            return $summary;
        }

        $now = $nowTs ?? time();
        $nowStr = gmdate('Y-m-d H:i:s', $now);

        $rows = DB::table(self::TABLE)
            ->where('status', 'pending')
            ->where(static function ($q) use ($nowStr): void {
                $q->whereNull('next_attempt_at')
                    ->orWhere('next_attempt_at', '<=', $nowStr);
            })
            ->orderBy('id')
            ->limit(max(1, min(100, $limit)))
            ->get();

        foreach ($rows as $row) {
            $summary['checked']++;
            $id = (int) ($row->id ?? 0);
            $channel = (string) ($row->channel ?? 'webhook');
            $attempts = (int) ($row->attempts ?? 0) + 1;
            $maxAttempts = max(1, (int) ($row->max_attempts ?? self::MAX_ATTEMPTS));
            $decoded = is_string($row->payload_json ?? null) ? json_decode($row->payload_json, true) : [];
            $payload = is_array($decoded) ? $decoded : [];

            $httpStatus = null;
            $errorMsg = '';
            $ok = false;

            try {
                if ($channel === 'email') {
                    $ok = $this->deliverEmail($payload);
                    if (! $ok) {
                        $errorMsg = 'Email delivery returned false.';
                    }
                } else {
                    $result = $this->deliverWebhook($payload, $now);
                    $ok = $result['ok'];
                    $httpStatus = $result['http_status'];
                    $errorMsg = $result['error'];
                }
            } catch (\Throwable $e) {
                $errorMsg = self::sanitizeDetail($e->getMessage());
            }

            if ($ok) {
                DB::table(self::TABLE)->where('id', $id)->update([
                    'status' => 'sent',
                    'attempts' => $attempts,
                    'http_status' => $httpStatus,
                    'last_error' => null,
                    'sent_at' => $nowStr,
                    'updated_at' => $nowStr,
                ]);
                $summary['sent']++;
            } elseif ($attempts >= $maxAttempts) {
                DB::table(self::TABLE)->where('id', $id)->update([
                    'status' => 'failed',
                    'attempts' => $attempts,
                    'http_status' => $httpStatus,
                    'last_error' => substr($errorMsg !== '' ? $errorMsg : 'Delivery failed', 0, 500),
                    'updated_at' => $nowStr,
                ]);
                $summary['failed']++;
                $summary['errors'][] = "Notification #{$id} ({$channel}) failed permanently: {$errorMsg}";
            } else {
                $backoffIdx = min(count(self::BACKOFF_SECONDS) - 1, max(0, $attempts - 1));
                $delay = self::BACKOFF_SECONDS[$backoffIdx];
                DB::table(self::TABLE)->where('id', $id)->update([
                    'status' => 'pending',
                    'attempts' => $attempts,
                    'http_status' => $httpStatus,
                    'last_error' => substr($errorMsg !== '' ? $errorMsg : 'Delivery failed; retrying', 0, 500),
                    'next_attempt_at' => gmdate('Y-m-d H:i:s', $now + $delay),
                    'updated_at' => $nowStr,
                ]);
                $summary['retried']++;
            }
        }

        return $summary;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{ok:bool,http_status:?int,error:string}
     */
    private function deliverWebhook(array $payload, ?int $nowTs = null): array
    {
        $rawUrl = (string) (function_exists('config') ? config('semaphore.notifications_webhook_url', '') : '');
        $allowHttp = (bool) (function_exists('config') ? config('semaphore.allow_http', false) : false);
        $url = self::validateWebhookUrl($rawUrl, $allowHttp);
        if ($url === '') {
            return ['ok' => false, 'http_status' => null, 'error' => 'Webhook URL is not configured.'];
        }

        $format = (string) (function_exists('config') ? config('semaphore.notifications_format', 'generic') : 'generic');
        $body = self::formatWebhookBody($payload, $format);
        $secret = (string) (function_exists('config') ? config('semaphore.notifications_webhook_secret', '') : '');
        $ts = $nowTs ?? time();

        $headers = [
            'Content-Type' => 'application/json',
            'User-Agent' => 'librenms-semaphore/notifications',
            'X-Semaphore-Timestamp' => (string) $ts,
        ];
        if ($secret !== '') {
            $headers['X-Semaphore-Signature'] = self::signBody($body, $secret, $ts);
        }

        $options = [
            'allow_redirects' => false,
            'connect_timeout' => self::TIMEOUT_SECONDS,
        ];
        $caBundle = trim((string) (function_exists('config') ? config('semaphore.ca_bundle', '') : ''));
        if ($caBundle !== '') {
            if (! is_file($caBundle) || ! is_readable($caBundle)) {
                return ['ok' => false, 'http_status' => null, 'error' => 'Configured CA bundle is not readable.'];
            }
            $options['verify'] = $caBundle;
        }

        $resp = Http::timeout(self::TIMEOUT_SECONDS)
            ->withOptions($options)
            ->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->post($url);

        $status = $resp->status();
        if ($status >= 300 && $status < 400) {
            return ['ok' => false, 'http_status' => $status, 'error' => "Webhook redirect blocked (HTTP {$status})."];
        }
        if ($resp->successful()) {
            return ['ok' => true, 'http_status' => $status, 'error' => ''];
        }

        return ['ok' => false, 'http_status' => $status, 'error' => "Webhook returned HTTP {$status}."];
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function deliverEmail(array $payload): bool
    {
        $recipients = self::parseRecipients((string) (function_exists('config') ? config('semaphore.notifications_email_recipients', '') : ''));
        if ($recipients === []) {
            throw new InvalidArgumentException('No valid notification email recipients configured.');
        }

        $subject = '[LibreNMS Semaphore] '.(string) ($payload['event'] ?? 'notification');
        if (! empty($payload['template'])) {
            $subject .= ': '.(string) $payload['template'];
        }
        $lines = [
            'Event: '.(string) ($payload['event'] ?? ''),
            'Time: '.(string) ($payload['time'] ?? ''),
            'Template: '.(string) ($payload['template'] ?? ''),
            'Status: '.(string) ($payload['status'] ?? ''),
            'Actor: '.(string) ($payload['actor'] ?? ''),
            'Targets: '.(is_array($payload['targets'] ?? null) ? implode(', ', $payload['targets']) : ''),
        ];
        if (! empty($payload['url'])) {
            $lines[] = 'Link: '.(string) $payload['url'];
        }
        if (! empty($payload['detail'])) {
            $lines[] = 'Detail: '.(string) $payload['detail'];
        }
        $message = implode("\n", $lines);

        if ($this->mailSender !== null) {
            return (bool) ($this->mailSender)(implode(',', $recipients), $subject, $message);
        }

        if (class_exists(\LibreNMS\Util\Mail::class)) {
            return (bool) \LibreNMS\Util\Mail::send(implode(',', $recipients), $subject, $message, false);
        }

        throw new \RuntimeException('LibreNMS Mail utility is unavailable.');
    }

    /**
     * Delete sent/failed notification rows older than retention days (default 30).
     * Never removes pending rows.
     */
    public function pruneOldDeliveries(?int $retentionDays = null, ?int $nowTs = null): int
    {
        try {
            if (! Schema::hasTable(self::TABLE)) {
                return 0;
            }
            $configured = function_exists('config') ? (int) config('semaphore.notifications_retention_days', 30) : 30;
            $days = max(1, min(365, $retentionDays ?? $configured));
            $cutoff = gmdate('Y-m-d H:i:s', ($nowTs ?? time()) - ($days * 86400));

            return (int) DB::table(self::TABLE)
                ->whereIn('status', ['sent', 'failed'])
                ->where(static function ($q) use ($cutoff): void {
                    $q->where('sent_at', '<', $cutoff)
                        ->orWhere(static function ($q2) use ($cutoff): void {
                            $q2->whereNull('sent_at')->where('updated_at', '<', $cutoff);
                        });
                })
                ->delete();
        } catch (\Throwable $e) {
            Log::warning('Semaphore notification retention prune failed', [
                'exception' => get_class($e),
            ]);

            return 0;
        }
    }

    /**
     * Return last N deliveries for Settings -> Diagnostics (no secret values).
     *
     * @return list<array<string,mixed>>
     */
    public function recentDeliveries(int $limit = 20): array
    {
        try {
            if (! Schema::hasTable(self::TABLE)) {
                return [];
            }

            $rows = DB::table(self::TABLE)
                ->orderByDesc('id')
                ->limit(max(1, min(100, $limit)))
                ->get(['id', 'event', 'channel', 'status', 'attempts', 'max_attempts', 'http_status', 'last_error', 'sent_at', 'created_at']);

            $out = [];
            foreach ($rows as $row) {
                $out[] = [
                    'id' => (int) ($row->id ?? 0),
                    'event' => (string) ($row->event ?? ''),
                    'channel' => (string) ($row->channel ?? ''),
                    'status' => (string) ($row->status ?? ''),
                    'attempts' => (int) ($row->attempts ?? 0),
                    'max_attempts' => (int) ($row->max_attempts ?? self::MAX_ATTEMPTS),
                    'http_status' => $row->http_status !== null ? (int) $row->http_status : null,
                    'last_error' => (string) ($row->last_error ?? ''),
                    'sent_at' => (string) ($row->sent_at ?? ''),
                    'created_at' => (string) ($row->created_at ?? ''),
                ];
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }
}
