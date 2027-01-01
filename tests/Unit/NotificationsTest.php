<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\Http\Middleware\EnsureNotReadOnly;
use LibreNMS\Plugins\Semaphore\Services\NotificationService;
use LibreNMS\Plugins\Semaphore\Services\SettingsService;
use PHPUnit\Framework\TestCase;

final class NotificationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__semaphore_test_config'] = [
            'semaphore.allow_http' => false,
            'semaphore.read_only_mode' => false,
            'semaphore.ca_bundle' => '',
            'semaphore.notifications_webhook_url' => 'https://hooks.example.test/sem',
            'semaphore.notifications_webhook_secret' => 'super-hmac-secret',
            'semaphore.notifications_format' => 'generic',
            'semaphore.notifications_email_recipients' => '',
            'semaphore.notifications_events' => implode(',', array_keys(NotificationService::EVENTS)),
        ];
        SqliteTestHarness::bootAndMigrate();
    }

    public function testEnqueuePerEventWhenEnabledAndSkippedWhenDisabled(): void
    {
        $svc = new NotificationService();

        foreach (array_keys(NotificationService::EVENTS) as $event) {
            $GLOBALS['__semaphore_test_config']['semaphore.notifications_events'] = $event;
            $queued = $svc->enqueue($event, [
                'template' => 'Upgrade AOS8',
                'targets' => ['sw-01'],
                'actor' => 'alice',
                'status' => 'failed',
                'url' => '/plugin/semaphore#task-42',
                'detail' => "Event {$event}",
            ]);
            self::assertSame(1, $queued, "Expected enabled event '{$event}' to enqueue 1 webhook row");

            foreach (array_keys(NotificationService::EVENTS) as $other) {
                if ($other === $event) {
                    continue;
                }
                self::assertSame(0, $svc->enqueue($other, ['template' => 'Ignored']), "Disabled event '{$other}' must not enqueue");
            }
        }

        self::assertSame(count(NotificationService::EVENTS), DB::table(NotificationService::TABLE)->count());
    }

    public function testWebhookSignatureAndFormatPresets(): void
    {
        $captured = [];
        Http::fake(static function (HttpClientRequest $req) use (&$captured) {
            $captured[] = [
                'body' => $req->body(),
                'ts' => $req->header('X-Semaphore-Timestamp')[0] ?? '',
                'sig' => $req->header('X-Semaphore-Signature')[0] ?? '',
            ];

            return Http::response(['ok' => true], 200);
        });

        $svc = new NotificationService();
        $secret = 'super-hmac-secret';

        foreach (['generic', 'slack', 'teams'] as $idx => $format) {
            $GLOBALS['__semaphore_test_config']['semaphore.notifications_format'] = $format;
            $ts = 1700000000 + $idx;
            $svc->enqueue('run_failed', [
                'template' => 'Firmware Upgrade',
                'targets' => ['sw-core-01'],
                'actor' => 'bob',
                'status' => 'error',
                'url' => 'https://librenms.example.test/plugin/semaphore#task-99',
                'detail' => "Preset {$format}",
            ], false, $ts);

            $res = $svc->deliverPending(1, $ts);
            self::assertSame(1, $res['sent']);
        }

        self::assertCount(3, $captured);
        foreach ($captured as $idx => $entry) {
            $expectedTs = (string) (1700000000 + $idx);
            self::assertSame($expectedTs, $entry['ts']);
            $expected = 'sha256='.hash_hmac('sha256', $expectedTs.'.'.$entry['body'], $secret);
            self::assertSame($expected, $entry['sig']);
        }

        $generic = json_decode($captured[0]['body'], true);
        self::assertSame('run_failed', $generic['event']);
        self::assertSame('Firmware Upgrade', $generic['template']);

        $slack = json_decode($captured[1]['body'], true);
        self::assertArrayHasKey('text', $slack);
        self::assertStringContainsString('Open in LibreNMS', $slack['text']);

        $teams = json_decode($captured[2]['body'], true);
        self::assertSame('MessageCard', $teams['@type'] ?? '');
        self::assertArrayHasKey('potentialAction', $teams);
    }

    public function testRetryBackoffThenMarksFailed(): void
    {
        Http::fake([
            'https://hooks.example.test/*' => Http::response('downstream error', 502),
        ]);

        $svc = new NotificationService();
        $t0 = 1700000000;
        self::assertSame(1, $svc->enqueue('run_lost', ['template' => 'Job A', 'status' => 'lost'], false, $t0));

        // Attempt 1 -> pending, next attempt +30s
        $r1 = $svc->deliverPending(10, $t0);
        self::assertSame(1, $r1['retried']);
        $row = DB::table(NotificationService::TABLE)->first();
        self::assertSame('pending', $row->status);
        self::assertSame(1, (int) $row->attempts);
        self::assertSame(gmdate('Y-m-d H:i:s', $t0 + 30), $row->next_attempt_at);

        // Before backoff expires: nothing checked
        self::assertSame(0, $svc->deliverPending(10, $t0 + 10)['checked']);

        // Attempt 2 -> pending, next attempt +120s
        $r2 = $svc->deliverPending(10, $t0 + 30);
        self::assertSame(1, $r2['retried']);
        $row = DB::table(NotificationService::TABLE)->first();
        self::assertSame(2, (int) $row->attempts);
        self::assertSame(gmdate('Y-m-d H:i:s', $t0 + 30 + 120), $row->next_attempt_at);

        // Attempt 3 -> pending, next attempt +300s
        $r3 = $svc->deliverPending(10, $t0 + 150);
        self::assertSame(1, $r3['retried']);
        $row = DB::table(NotificationService::TABLE)->first();
        self::assertSame(3, (int) $row->attempts);
        self::assertSame(gmdate('Y-m-d H:i:s', $t0 + 150 + 300), $row->next_attempt_at);

        // Attempt 4 -> terminal failed
        $r4 = $svc->deliverPending(10, $t0 + 450);
        self::assertSame(1, $r4['failed']);
        $row = DB::table(NotificationService::TABLE)->first();
        self::assertSame('failed', $row->status);
        self::assertSame(4, (int) $row->attempts);
        self::assertSame(502, (int) $row->http_status);
    }

    public function testHttpsEnforcementAndRedirectBlocking(): void
    {
        try {
            NotificationService::validateWebhookUrl('http://hooks.example.test/sem', false);
            self::fail('Expected plain HTTP webhook URL to be rejected when allow_http is false.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        self::assertSame(
            'http://hooks.example.test/sem',
            NotificationService::validateWebhookUrl('http://hooks.example.test/sem', true)
        );

        try {
            NotificationService::validateWebhookUrl('file:///etc/passwd', true);
            self::fail('Expected non-HTTP scheme to be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        Http::fake([
            'https://hooks.example.test/*' => Http::response('', 302, ['Location' => 'https://evil.example.test/hook']),
        ]);
        $svc = new NotificationService();
        $t0 = 1700001000;
        $svc->enqueue('run_failed', ['template' => 'Test Redirect'], false, $t0);
        $res = $svc->deliverPending(1, $t0);
        self::assertSame(1, $res['retried']);
        $row = DB::table(NotificationService::TABLE)->first();
        self::assertStringContainsString('redirect blocked', strtolower((string) $row->last_error));
    }

    public function testPayloadRedactionAndDetailLengthCap(): void
    {
        $longReason = str_repeat('x', 260);
        $payload = NotificationService::buildPayload('approval_requested', [
            'template' => 'Core Switch Change',
            'targets' => ['sw-01', 'sw-02'],
            'actor' => 'alice',
            'status' => 'pending',
            'url' => '/plugin/semaphore#approvals',
            'detail' => "Bearer abc123secret token=tok999 password=pw! {$longReason}",
            'survey' => ['enable_password' => 'SHOULD_NOT_APPEAR'],
            'output' => 'FULL TASK OUTPUT SHOULD_NOT_APPEAR',
            'token' => 'RAW_TOKEN_SHOULD_NOT_APPEAR',
        ]);

        self::assertSame(
            ['event', 'time', 'template', 'targets', 'actor', 'status', 'url', 'detail'],
            array_keys($payload)
        );
        $encoded = (string) json_encode($payload);
        self::assertStringNotContainsString('SHOULD_NOT_APPEAR', $encoded);
        self::assertStringNotContainsString('abc123secret', $encoded);
        self::assertStringNotContainsString('tok999', $encoded);
        self::assertStringNotContainsString('pw!', $encoded);
        self::assertLessThanOrEqual(NotificationService::MAX_DETAIL_LENGTH, mb_strlen($payload['detail']));
    }

    public function testReadOnlyModeBlocksTestNotificationRoute(): void
    {
        self::assertArrayNotHasKey(
            'semaphore.settings.notifications.test',
            EnsureNotReadOnly::ALLOW_LIST,
            'Send test notification route must be blocked in read-only mode.'
        );

        $GLOBALS['__semaphore_test_config']['semaphore.read_only_mode'] = true;
        $mw = new EnsureNotReadOnly();
        $req = Request::create('/plugin/semaphore/settings/notifications/test', 'POST');
        $route = new class {
            public function getName(): string
            {
                return 'semaphore.settings.notifications.test';
            }
        };
        $req->setRouteResolver(static fn () => $route);

        $resp = $mw->handle($req, static fn () => response('should-not-reach', 200));
        self::assertSame(423, $resp->getStatusCode());
    }

    public function testSettingsEncryptsWebhookSecretAndEmailChannelWorks(): void
    {
        $encryptor = static fn (string $v): string => 'enc:'.base64_encode($v);
        $decryptor = static fn (string $v): string => str_starts_with($v, 'enc:') ? (string) base64_decode(substr($v, 4)) : '';

        $saved = SettingsService::normalizeForSave([
            'url' => 'https://sem.example.test',
            'project_id' => '1',
            'notifications_webhook_url' => 'https://hooks.slack.com/services/T00/B00/SECRET_PATH',
            'notifications_webhook_secret' => 'top-secret-hmac',
            'notifications_format' => 'slack',
            'notifications_email_recipients' => 'netops@example.test, invalid-email',
            'notifications_events' => ['run_failed', 'rollout_paused'],
        ], [], $encryptor);

        self::assertArrayNotHasKey('notifications_webhook_url', $saved);
        self::assertArrayHasKey('notifications_webhook_url_encrypted', $saved);
        self::assertStringNotContainsString('SECRET_PATH', $saved['notifications_webhook_url_encrypted']);
        self::assertArrayNotHasKey('notifications_webhook_secret', $saved);
        self::assertArrayHasKey('notifications_webhook_secret_encrypted', $saved);
        self::assertSame('netops@example.test', $saved['notifications_email_recipients']);
        self::assertSame('run_failed,rollout_paused', $saved['notifications_events']);

        // Blank field preserves existing encrypted webhook URL
        $kept = SettingsService::normalizeForSave([
            'url' => 'https://sem.example.test',
            'project_id' => '1',
            'notifications_webhook_url' => '',
            'notifications_webhook_secret' => '',
        ], $saved, $encryptor);
        self::assertSame($saved['notifications_webhook_url_encrypted'], $kept['notifications_webhook_url_encrypted']);
        self::assertSame($saved['notifications_webhook_secret_encrypted'], $kept['notifications_webhook_secret_encrypted']);

        // Clear checkbox removes encrypted webhook URL
        $cleared = SettingsService::normalizeForSave([
            'url' => 'https://sem.example.test',
            'project_id' => '1',
            'clear_notifications_webhook_url' => '1',
        ], $saved, $encryptor);
        self::assertArrayNotHasKey('notifications_webhook_url_encrypted', $cleared);

        // Masking and host-only diagnostics helper
        self::assertSame('https://hooks.slack.com/…/••••', NotificationService::maskWebhookUrl('https://hooks.slack.com/services/T00/B00/SECRET_PATH'));
        self::assertSame('hooks.slack.com', NotificationService::webhookHost('https://hooks.slack.com/services/T00/B00/SECRET_PATH'));

        $effective = SettingsService::resolveEffectiveConfig($saved, [
            'notifications_webhook_url' => '',
            'notifications_webhook_secret' => '',
        ], $decryptor);
        self::assertSame('https://hooks.slack.com/services/T00/B00/SECRET_PATH', $effective['notifications_webhook_url']);
        self::assertSame('top-secret-hmac', $effective['notifications_webhook_secret']);

        // Email delivery via injected sender
        $sentMail = [];
        $GLOBALS['__semaphore_test_config']['semaphore.notifications_webhook_url'] = '';
        $GLOBALS['__semaphore_test_config']['semaphore.notifications_email_recipients'] = 'netops@example.test';
        $GLOBALS['__semaphore_test_config']['semaphore.notifications_events'] = 'rollout_paused';
        $svc = new NotificationService(static function (string $to, string $subject, string $msg) use (&$sentMail): bool {
            $sentMail[] = compact('to', 'subject', 'msg');

            return true;
        });
        self::assertSame(1, $svc->enqueue('rollout_paused', ['template' => 'Branch Rollout', 'status' => 'paused', 'detail' => 'Canary failed']));
        $res = $svc->deliverPending(5);
        self::assertSame(1, $res['sent']);
        self::assertCount(1, $sentMail);
        self::assertSame('netops@example.test', $sentMail[0]['to']);
    }

    public function testManuallyStoppedRunDoesNotEmitRunFailed(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.notifications_events'] = 'run_failed';
        $GLOBALS['__semaphore_test_config']['semaphore.auto_validation'] = false;

        $baseRun = [
            'project_id' => 3,
            'template_id' => 7,
            'username' => 'alice',
            'status' => 'running',
            'dry_run' => 0,
            'device_ids' => json_encode([101]),
            'run_uuid' => 'uuid-stop-test',
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        DB::table('semaphore_runs')->insert($baseRun + ['task_id' => 501]);
        DB::table('semaphore_runs')->insert($baseRun + ['task_id' => 502, 'run_uuid' => 'uuid-fail-test']);

        $runs = new \LibreNMS\Plugins\Semaphore\Services\RunRecordStore();
        $postVal = new \LibreNMS\Plugins\Semaphore\Services\PostRunValidationService(
            $runs,
            new \LibreNMS\Plugins\Semaphore\Services\DeviceLockService(),
            new \LibreNMS\Plugins\Semaphore\Services\DeviceStateSnapshotService(),
            null,
            new \LibreNMS\Plugins\Semaphore\Services\OxidizedService()
        );

        $stoppedRec = $runs->findByTask(3, 501);
        $failedRec = $runs->findByTask(3, 502);
        self::assertNotNull($stoppedRec);
        self::assertNotNull($failedRec);

        $postVal->finalizeTerminalRun($stoppedRec, 'stopped');
        self::assertSame(0, DB::table(NotificationService::TABLE)->where('event', 'run_failed')->count());

        $postVal->finalizeTerminalRun($failedRec, 'error');
        self::assertSame(1, DB::table(NotificationService::TABLE)->where('event', 'run_failed')->count());
    }

    public function testRetentionPrunesOldSentAndFailedButKeepsRecentAndPending(): void
    {
        $now = 1700000000;
        $oldStr = gmdate('Y-m-d H:i:s', $now - (31 * 86400));
        $recentStr = gmdate('Y-m-d H:i:s', $now - (10 * 86400));

        DB::table(NotificationService::TABLE)->insert([
            ['event' => 'run_failed', 'channel' => 'webhook', 'status' => 'sent', 'attempts' => 1, 'max_attempts' => 4, 'payload_json' => '{}', 'sent_at' => $oldStr, 'created_at' => $oldStr, 'updated_at' => $oldStr],
            ['event' => 'run_failed', 'channel' => 'webhook', 'status' => 'failed', 'attempts' => 4, 'max_attempts' => 4, 'payload_json' => '{}', 'sent_at' => null, 'created_at' => $oldStr, 'updated_at' => $oldStr],
            ['event' => 'run_failed', 'channel' => 'webhook', 'status' => 'sent', 'attempts' => 1, 'max_attempts' => 4, 'payload_json' => '{}', 'sent_at' => $recentStr, 'created_at' => $recentStr, 'updated_at' => $recentStr],
            ['event' => 'run_failed', 'channel' => 'webhook', 'status' => 'pending', 'attempts' => 0, 'max_attempts' => 4, 'payload_json' => '{}', 'sent_at' => null, 'created_at' => $oldStr, 'updated_at' => $oldStr],
        ]);

        $svc = new NotificationService();
        $pruned = $svc->pruneOldDeliveries(30, $now);
        self::assertSame(2, $pruned);
        self::assertSame(2, DB::table(NotificationService::TABLE)->count());
        self::assertSame(1, DB::table(NotificationService::TABLE)->where('status', 'pending')->count());
        self::assertSame(1, DB::table(NotificationService::TABLE)->where('status', 'sent')->count());
    }
}
