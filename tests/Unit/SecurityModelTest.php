<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use LibreNMS\Plugins\Semaphore\Services\ChangeApprovalService;
use LibreNMS\Plugins\Semaphore\Services\SemaphorePolicy;
use PHPUnit\Framework\TestCase;

final class SecurityModelTest extends TestCase
{
    public function testApprovalValidationRejectsEmptyScopeAndTamperedParams(): void
    {
        $now = 1797000000;
        $hash = hash('sha256', 'canonical-payload');
        $record = [
            'id' => 1,
            'status' => 'approved',
            'project_id' => 3,
            'template_id' => 9,
            'requester_user_id' => 11,
            'expires_at' => gmdate('c', $now + 600),
            'payload' => ['device_ids' => [101], 'params_hash' => $hash],
        ];

        self::assertTrue(ChangeApprovalService::validateApprovedRecord($record, 3, 9, [101], 11, $hash, $now)['valid']);
        self::assertFalse(ChangeApprovalService::validateApprovedRecord($record, 3, 9, [101], 22, $hash, $now)['valid']);
        self::assertFalse(ChangeApprovalService::validateApprovedRecord($record, 3, 9, [101], 11, 'other', $now)['valid']);

        $empty = $record;
        $empty['payload'] = ['device_ids' => []];
        self::assertFalse(ChangeApprovalService::validateApprovedRecord($empty, 3, 9, [101], 11, $hash, $now)['valid']);
    }

    public function testServiceNowTicketBlocksEncodedQueryOperators(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.servicenow_ticket_regex'] = '/.*/';
        $res = ChangeApprovalService::verifyServiceNowTicket('CHG123456^ORstate=1');
        self::assertFalse($res['format_valid']);
        self::assertFalse($res['verified']);
    }

    public function testPemAndVendorSecretRedaction(): void
    {
        $out = "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEAsecret\n-----END RSA PRIVATE KEY-----\nenable secret 5 \$1\$abc\$xyz";
        $redacted = SemaphorePolicy::redactSensitiveOutput($out);
        self::assertStringNotContainsString('MIIEowIBAAKCAQEAsecret', $redacted);
        self::assertStringNotContainsString('$1$abc$xyz', $redacted);
    }
}
