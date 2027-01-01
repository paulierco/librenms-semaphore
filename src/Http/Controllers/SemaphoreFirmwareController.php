<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;
use LibreNMS\Plugins\Semaphore\Services\AuditLogger;
use LibreNMS\Plugins\Semaphore\Services\ErrorSanitizer;
use LibreNMS\Plugins\Semaphore\Services\FirmwareComplianceService;
use LibreNMS\Plugins\Semaphore\Services\FirmwarePolicyStore;

final class SemaphoreFirmwareController
{
    public function report(Request $request, FirmwarePolicyStore $store): JsonResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        $user = $request->user();
        $devices = $this->loadAccessibleDevices($user);
        $policies = $store->all();
        $report = FirmwareComplianceService::evaluateFleet($devices, $policies);

        return response()->json(['ok' => true, 'policies' => $policies] + $report);
    }

    public function store(Request $request, FirmwarePolicyStore $store): JsonResponse|RedirectResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        try {
            $validated = FirmwareComplianceService::validatePolicy($request->all());
            $saved = $store->upsert($validated);
            $actor = (string) ($request->user()?->username ?: 'admin');
            AuditLogger::recordResourceChange($actor, "updated firmware policy for {$saved['os']} ({$saved['approved_version']})", 'firmware_policy', (int) $saved['id']);

            if ($request->expectsJson()) {
                return response()->json(['ok' => true, 'policy' => $saved]);
            }

            return redirect()->back()->with('semaphore_settings_saved', "Saved firmware policy for {$saved['os']} ({$saved['model_pattern']}): {$saved['approved_version']}.");
        } catch (InvalidArgumentException $e) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            return redirect()->back()->withInput()->with('semaphore_settings_error', $e->getMessage());
        }
    }

    public function import(Request $request, FirmwarePolicyStore $store): JsonResponse|RedirectResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        try {
            $raw = is_string($request->input('catalog')) ? $request->input('catalog') : '';
            $entries = FirmwareComplianceService::parseOfflineImport($raw);
            $count = DB::transaction(static function () use ($entries, $store): int {
                $imported = 0;
                foreach ($entries as $entry) {
                    $store->upsert($entry);
                    $imported++;
                }

                return $imported;
            });
            $actor = (string) ($request->user()?->username ?: 'admin');
            AuditLogger::recordResourceChange($actor, "imported {$count} offline firmware policies", 'firmware_catalog', $count);

            if ($request->expectsJson()) {
                return response()->json(['ok' => true, 'imported' => $count]);
            }

            return redirect()->back()->with('semaphore_settings_saved', "Imported {$count} firmware compliance polic".($count === 1 ? 'y' : 'ies').' offline.');
        } catch (InvalidArgumentException $e) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            return redirect()->back()->withInput()->with('semaphore_settings_error', $e->getMessage());
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return ErrorSanitizer::json($e, 'Failed to import firmware catalog.', 500, ['action' => 'firmware.import']);
            }
            $cap = ErrorSanitizer::capture($e, 'Failed to import firmware catalog.', ['action' => 'firmware.import']);

            return redirect()->back()->withInput()->with('semaphore_settings_error', $cap['message']);
        }
    }

    public function export(FirmwarePolicyStore $store): Response
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        $json = json_encode([
            'exported_at' => gmdate('c'),
            'policies' => $store->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return response(is_string($json) ? $json."\n" : "{}\n", 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="librenms-firmware-matrix-'.gmdate('Ymd').'.json"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(int $policy, Request $request, FirmwarePolicyStore $store): JsonResponse|RedirectResponse
    {
        abort_unless(SemaphoreServiceProvider::isEnabled(), 404);
        Gate::authorize('plugin.admin');

        $store->delete($policy);
        $actor = (string) ($request->user()?->username ?: 'admin');
        AuditLogger::recordResourceChange($actor, 'deleted firmware policy', 'firmware_policy', $policy);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->back()->with('semaphore_settings_saved', "Deleted firmware policy #{$policy}.");
    }

    /** @return list<array{device_id:int,hostname:string,os:string,hardware:string,version:string,location:string}> */
    public static function loadAccessibleDevices(?object $user): array
    {
        try {
            $rows = Device::query()
                ->hasAccess($user)
                ->with(['location' => static fn ($q) => $q->select(['id', 'location'])])
                ->orderBy('hostname')
                ->get(['device_id', 'hostname', 'os', 'hardware', 'version', 'location_id']);

            $out = [];
            foreach ($rows as $d) {
                $out[] = [
                    'device_id' => (int) $d->device_id,
                    'hostname' => (string) $d->hostname,
                    'os' => (string) ($d->os ?? ''),
                    'hardware' => (string) ($d->hardware ?? ''),
                    'version' => (string) ($d->version ?? ''),
                    'location' => trim((string) ($d->location->location ?? '')),
                ];
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }
}
