<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Persistent storage for the offline-importable Approved Firmware & Vulnerability Matrix (Section 7).
 */
class FirmwarePolicyStore
{
    public const TABLE = 'semaphore_firmware_policies';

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
                    $table->string('os', 64);
                    $table->string('platform_label', 100)->default('');
                    $table->string('model_pattern', 100)->default('*');
                    $table->string('approved_version', 80);
                    $table->string('min_supported_version', 80)->default('');
                    $table->string('image_filename', 180)->default('');
                    $table->string('image_sha256', 64)->default('');
                    $table->text('cve_notes')->nullable();
                    $table->unsignedInteger('upgrade_template_id')->nullable();
                    $table->timestamps();

                    $table->unique(['os', 'model_pattern'], 'semaphore_fw_os_model_uq');
                });
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_firmware_policies table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        $out = [];
        foreach (DB::table(self::TABLE)->orderBy('os')->orderBy('model_pattern')->get() as $row) {
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    /** @param array<string,mixed> $policy @return array<string,mixed> */
    public function upsert(array $policy): array
    {
        if (! $this->ensureTable()) {
            throw new RuntimeException('Firmware policies table is unavailable.');
        }
        $os = strtolower(trim((string) $policy['os']));
        $model = trim((string) ($policy['model_pattern'] ?? '*')) ?: '*';
        $now = now();

        $payload = [
            'os' => substr($os, 0, 64),
            'platform_label' => substr(trim((string) ($policy['platform_label'] ?? '')), 0, 100),
            'model_pattern' => substr($model, 0, 100),
            'approved_version' => substr(trim((string) $policy['approved_version']), 0, 80),
            'min_supported_version' => substr(trim((string) ($policy['min_supported_version'] ?? '')), 0, 80),
            'image_filename' => substr(trim((string) ($policy['image_filename'] ?? '')), 0, 180),
            'image_sha256' => substr(strtolower(trim((string) ($policy['image_sha256'] ?? ''))), 0, 64),
            'cve_notes' => isset($policy['cve_notes']) && trim((string) $policy['cve_notes']) !== ''
                ? substr(trim((string) $policy['cve_notes']), 0, 1000)
                : null,
            'upgrade_template_id' => ! empty($policy['upgrade_template_id']) ? (int) $policy['upgrade_template_id'] : null,
            'updated_at' => $now,
        ];

        $existing = DB::table(self::TABLE)->where('os', $payload['os'])->where('model_pattern', $payload['model_pattern'])->first();
        if ($existing !== null) {
            DB::table(self::TABLE)->where('id', $existing->id)->update($payload);
            $id = (int) $existing->id;
        } else {
            $payload['created_at'] = $now;
            $id = (int) DB::table(self::TABLE)->insertGetId($payload);
        }

        $row = DB::table(self::TABLE)->where('id', $id)->first();

        return $row !== null ? $this->hydrate($row) : ($payload + ['id' => $id]);
    }

    public function delete(int $id): bool
    {
        if ($id <= 0 || ! $this->ensureTable()) {
            return false;
        }

        return DB::table(self::TABLE)->where('id', $id)->delete() > 0;
    }

    /** @return array<string,mixed> */
    private function hydrate(object $row): array
    {
        return [
            'id' => (int) ($row->id ?? 0),
            'os' => (string) ($row->os ?? ''),
            'platform_label' => (string) ($row->platform_label ?? ''),
            'model_pattern' => (string) ($row->model_pattern ?? '*'),
            'approved_version' => (string) ($row->approved_version ?? ''),
            'min_supported_version' => (string) ($row->min_supported_version ?? ''),
            'image_filename' => (string) ($row->image_filename ?? ''),
            'image_sha256' => (string) ($row->image_sha256 ?? ''),
            'cve_notes' => isset($row->cve_notes) ? (string) $row->cve_notes : '',
            'upgrade_template_id' => isset($row->upgrade_template_id) ? (int) $row->upgrade_template_id : null,
        ];
    }
}
