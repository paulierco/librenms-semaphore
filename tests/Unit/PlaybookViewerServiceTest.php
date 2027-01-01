<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Tests;

use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\Services\PlaybookViewerService;
use LibreNMS\Plugins\Semaphore\Services\ReportService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PlaybookViewerServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__semaphore_test_config'] = [
            'semaphore.url' => 'https://sem.example.test',
            'semaphore.allow_http' => false,
            'semaphore.reports_api_token' => 'secret-reports-token',
            'semaphore.reports_api_url' => 'https://reports.example.test',
            'semaphore.ca_bundle' => '',
            'semaphore.playbook_viewer' => true,
        ];
    }

    public function testValidatePathBlocksTraversalSecretsAndDisallowedExtensions(): void
    {
        self::assertSame('playbooks/upgrade.yml', PlaybookViewerService::validatePath('playbooks/upgrade.yml'));
        self::assertSame('roles/ntp/templates/ntp.j2', PlaybookViewerService::validatePath('roles/ntp/templates/ntp.j2'));

        $blocked = [
            '../etc/passwd.yml',
            '/etc/passwd.yml',
            'playbooks\\win.yml',
            'group_vars/all/vault.yml',
            'my_secret_vars.yaml',
            'certs/server.key',
            'certs/ca.pem',
            'ssh/id_rsa',
            '.env',
            '.env.production',
            'scripts/run.sh',
            'binary.bin',
        ];
        foreach ($blocked as $bad) {
            try {
                PlaybookViewerService::validatePath($bad);
                self::fail("Expected path '{$bad}' to be rejected");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTreeFiltersOutSecretAndInvalidPaths(): void
    {
        $transport = static fn (string $url, array $query): array => [
            'status' => 200,
            'body' => json_encode([
                'commit' => 'abcdef1234567890',
                'files' => [
                    ['path' => 'site.yml', 'size' => 120, 'mtime' => '2026-12-01T10:00:00Z'],
                    ['path' => 'group_vars/vault.yml', 'size' => 80, 'mtime' => ''],
                    ['path' => 'id_ed25519', 'size' => 400, 'mtime' => ''],
                    ['path' => '../escape.yml', 'size' => 10, 'mtime' => ''],
                    ['path' => 'notes.md', 'size' => 50, 'mtime' => ''],
                ],
            ], JSON_THROW_ON_ERROR),
        ];

        $svc = new PlaybookViewerService(new ReportService(), $transport);
        $tree = $svc->tree(4);
        self::assertSame('abcdef123456', $tree['commit']);
        self::assertSame(['site.yml', 'notes.md'], array_column($tree['files'], 'path'));
    }

    public function testFileBlocksAnsibleVaultOversizeAndDetectsHints(): void
    {
        $vaultTransport = static fn (): array => [
            'status' => 200,
            'body' => json_encode(['content' => "\$ANSIBLE_VAULT;1.1;AES256\n313233"]),
        ];
        $svcVault = new PlaybookViewerService(new ReportService(), $vaultTransport);
        try {
            $svcVault->file(1, 'vars/main.yml');
            self::fail('Expected Ansible Vault file to be rejected');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Vault', $e->getMessage());
        }

        $bigTransport = static fn (): array => [
            'status' => 200,
            'body' => str_repeat('a', PlaybookViewerService::MAX_FILE_BYTES + 1),
        ];
        $svcBig = new PlaybookViewerService(new ReportService(), $bigTransport);
        try {
            $svcBig->file(1, 'big.yml');
            self::fail('Expected >256KB file to be rejected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('256 KB', $e->getMessage());
        }

        $okTransport = static fn (): array => [
            'status' => 200,
            'body' => json_encode([
                'commit' => '12345678',
                'mtime' => '2026-12-10T09:00:00Z',
                'content' => "- name: Configure and reload\n  cli_config:\n    config: ntp server 10.0.0.1\n  cli_command:\n    command: write memory\n# reload scheduled\n",
            ]),
        ];
        $svcOk = new PlaybookViewerService(new ReportService(), $okTransport);
        $file = $svcOk->file(1, 'upgrade.yml');
        self::assertSame('12345678', $file['commit']);
        self::assertContains('Changes devices', $file['hints']);
        self::assertContains('Saves / runs CLI commands', $file['hints']);
        self::assertContains('Reloads', $file['hints']);
    }

    public function testDisabledFlagRefusesRequests(): void
    {
        $GLOBALS['__semaphore_test_config']['semaphore.playbook_viewer'] = false;
        $svc = new PlaybookViewerService(new ReportService(), static fn (): array => ['status' => 200, 'body' => '{}']);
        $this->expectException(RuntimeException::class);
        $svc->tree(1);
    }
}
