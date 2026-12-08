<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Site-Level Change Calendar Service (Section 4.9):
 * Enforces per-location deployment windows across hundreds of sites:
 *   - Site-local IANA timezones & allowed maintenance hours (including overnight windows)
 *   - Allowed days of week
 *   - Site blackout periods & regional holidays
 *   - Per-site max concurrent devices & global max concurrent locations
 *   - Critical manufacturing infrastructure restrictions
 *   - Audited emergency change override
 */
class SiteCalendarService
{
    public const TABLE = 'semaphore_site_calendars';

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
                    $table->string('location_pattern', 120)->unique('semaphore_site_cal_loc_uq');
                    $table->string('timezone', 64)->default('UTC');
                    $table->string('allowed_days', 64)->default('Mon,Tue,Wed,Thu,Fri,Sat,Sun');
                    $table->unsignedTinyInteger('allowed_start_hour')->default(0);
                    $table->unsignedTinyInteger('allowed_end_hour')->default(24);
                    $table->json('blackout_periods')->nullable();
                    $table->unsignedInteger('max_concurrent_devices')->default(0);
                    $table->unsignedInteger('max_concurrent_locations')->default(0);
                    $table->boolean('critical_infrastructure')->default(false);
                    $table->string('notes', 255)->default('');
                    $table->timestamps();
                });
            }
            self::$tableChecked = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('Semaphore plugin: semaphore_site_calendars table unavailable', ['exception' => get_class($e)]);

            return false;
        }
    }

    /**
     * Validate a site calendar rule.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function validateRule(array $input): array
    {
        $pattern = trim((string) ($input['location_pattern'] ?? ''));
        if ($pattern === '' || strlen($pattern) > 120) {
            throw new InvalidArgumentException('Location pattern is required (e.g. "Plant-DE-*" or "Berlin-HQ").');
        }
        $tz = trim((string) ($input['timezone'] ?? 'UTC')) ?: 'UTC';
        try {
            new DateTimeZone($tz);
        } catch (\Throwable) {
            throw new InvalidArgumentException("Invalid IANA timezone '{$tz}'.");
        }

        $startHour = max(0, min(23, (int) ($input['allowed_start_hour'] ?? 0)));
        $endHour = max(0, min(24, (int) ($input['allowed_end_hour'] ?? 24)));
        $daysRaw = trim((string) ($input['allowed_days'] ?? 'Mon,Tue,Wed,Thu,Fri,Sat,Sun'));
        $validDays = ['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'];
        $days = [];
        if ($daysRaw === '*') {
            $days = array_values($validDays);
        } else {
            foreach (explode(',', $daysRaw) as $d) {
                $k = strtolower(substr(trim($d), 0, 3));
                if (isset($validDays[$k])) {
                    $days[$validDays[$k]] = true;
                }
            }
            $days = array_keys($days);
        }
        if ($days === []) {
            throw new InvalidArgumentException('At least one valid allowed day (Mon..Sun) is required.');
        }

        $blackouts = [];
        $rawBo = $input['blackout_periods'] ?? [];
        if (is_string($rawBo) && trim($rawBo) !== '') {
            $decoded = json_decode($rawBo, true);
            $rawBo = is_array($decoded) ? $decoded : [];
        }
        if (is_array($rawBo)) {
            foreach ($rawBo as $b) {
                if (! is_array($b)) {
                    continue;
                }
                $s = trim((string) ($b['start'] ?? ''));
                $e = trim((string) ($b['end'] ?? ''));
                if ($s !== '' && $e !== '' && strtotime($s) !== false && strtotime($e) !== false) {
                    $blackouts[] = [
                        'start' => $s,
                        'end' => $e,
                        'reason' => substr(trim((string) ($b['reason'] ?? 'Blackout / Holiday')), 0, 120),
                    ];
                }
            }
        }

        return [
            'location_pattern' => $pattern,
            'timezone' => $tz,
            'allowed_days' => implode(',', $days),
            'allowed_start_hour' => $startHour,
            'allowed_end_hour' => $endHour,
            'blackout_periods' => $blackouts,
            'max_concurrent_devices' => max(0, min(500, (int) ($input['max_concurrent_devices'] ?? 0))),
            'max_concurrent_locations' => max(0, min(500, (int) ($input['max_concurrent_locations'] ?? 0))),
            'critical_infrastructure' => ! empty($input['critical_infrastructure']),
            'notes' => substr(trim((string) ($input['notes'] ?? '')), 0, 255),
        ];
    }

    /**
     * Find the most specific calendar rule matching a LibreNMS location name (exact > specific glob > `*`).
     *
     * @param list<array<string,mixed>> $rules
     * @return ?array<string,mixed>
     */
    public static function matchRule(string $location, array $rules): ?array
    {
        $locLower = strtolower(trim($location));
        $best = null;
        $bestScore = -1;

        foreach ($rules as $rule) {
            $pat = strtolower(trim((string) ($rule['location_pattern'] ?? '')));
            if ($pat === '') {
                continue;
            }
            $score = -1;
            if ($pat === '*') {
                $score = 1;
            } elseif ($locLower !== '') {
                $hasWild = str_contains($pat, '*') || str_contains($pat, '?');
                if (! $hasWild && $pat === $locLower) {
                    $score = 100000 + strlen($pat);
                } elseif (fnmatch($pat, $locLower)) {
                    $lit = strlen(str_replace(['*', '?'], '', $pat));
                    $score = 1000 + ($lit * 10) + strlen($pat);
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $rule;
            }
        }

        return $best;
    }

    /**
     * Evaluate whether a deployment is permitted right now at a site under its calendar rule.
     *
     * @param ?array<string,mixed> $rule
     * @return array{allowed:bool,reason:string,site_local_time:string,timezone:string,override_used:bool}
     */
    public static function evaluateWindow(
        string $location,
        ?array $rule,
        ?int $nowTs = null,
        int $activeSiteDevices = 0,
        int $activeLocationsCount = 0,
        bool $emergencyOverride = false,
        string $overrideReason = '',
    ): array {
        $ts = $nowTs ?? time();
        if ($rule === null) {
            return [
                'allowed' => true,
                'reason' => 'No site calendar restrictions configured.',
                'site_local_time' => gmdate('c', $ts),
                'timezone' => 'UTC',
                'override_used' => false,
            ];
        }

        $tzName = (string) ($rule['timezone'] ?? 'UTC');
        try {
            $tz = new DateTimeZone($tzName);
        } catch (\Throwable) {
            $tz = new DateTimeZone('UTC');
            $tzName = 'UTC';
        }
        $local = (new DateTimeImmutable('@'.$ts))->setTimezone($tz);
        $localStr = $local->format('Y-m-d H:i T');

        if ($emergencyOverride) {
            if (trim($overrideReason) === '') {
                return [
                    'allowed' => false,
                    'reason' => 'Emergency change override requires a non-empty audit justification.',
                    'site_local_time' => $localStr,
                    'timezone' => $tzName,
                    'override_used' => false,
                ];
            }

            return [
                'allowed' => true,
                'reason' => 'Emergency override granted: '.trim($overrideReason),
                'site_local_time' => $localStr,
                'timezone' => $tzName,
                'override_used' => true,
            ];
        }

        // 1. Check blackout periods / regional holidays in site-local timezone
        $blackouts = is_array($rule['blackout_periods'] ?? null) ? $rule['blackout_periods'] : [];
        foreach ($blackouts as $bo) {
            $sRaw = (string) ($bo['start'] ?? '');
            $eRaw = (string) ($bo['end'] ?? '');
            if ($sRaw === '' || $eRaw === '') {
                continue;
            }
            try {
                $sDt = new DateTimeImmutable(strlen($sRaw) === 10 ? $sRaw.' 00:00:00' : $sRaw, $tz);
                $eDt = new DateTimeImmutable(strlen($eRaw) === 10 ? $eRaw.' 23:59:59' : $eRaw, $tz);
                if ($local >= $sDt && $local <= $eDt) {
                    $boReason = (string) ($bo['reason'] ?? 'Blackout period');

                    return [
                        'allowed' => false,
                        'reason' => "Blocked by site blackout/holiday at {$location}: {$boReason} ({$sRaw} to {$eRaw}, local {$localStr}).",
                        'site_local_time' => $localStr,
                        'timezone' => $tzName,
                        'override_used' => false,
                    ];
                }
            } catch (\Throwable) {
            }
        }

        // 2. Check allowed days of week
        $dayName = $local->format('D');
        $allowedDays = array_map('trim', explode(',', (string) ($rule['allowed_days'] ?? 'Mon,Tue,Wed,Thu,Fri,Sat,Sun')));
        if (! in_array($dayName, $allowedDays, true)) {
            return [
                'allowed' => false,
                'reason' => "Outside allowed deployment days for {$location} (today is {$dayName}; allowed: ".implode(', ', $allowedDays)."; local {$localStr}).",
                'site_local_time' => $localStr,
                'timezone' => $tzName,
                'override_used' => false,
            ];
        }

        // 3. Check allowed maintenance hours (supports both daytime e.g. 2..6 and overnight e.g. 22..5)
        $hour = (int) $local->format('G');
        $startH = (int) ($rule['allowed_start_hour'] ?? 0);
        $endH = (int) ($rule['allowed_end_hour'] ?? 24);
        $inWindow = $startH <= $endH
            ? ($hour >= $startH && $hour < $endH)
            : ($hour >= $startH || $hour < $endH);

        if (! $inWindow) {
            $crit = ! empty($rule['critical_infrastructure']) ? ' [Critical Manufacturing Infrastructure]' : '';

            return [
                'allowed' => false,
                'reason' => "Outside allowed maintenance hours for {$location}{$crit} (allowed {$startH}:00–{$endH}:00 {$tzName}; local {$localStr}).",
                'site_local_time' => $localStr,
                'timezone' => $tzName,
                'override_used' => false,
            ];
        }

        // 4. Per-site max concurrent devices
        $maxSite = (int) ($rule['max_concurrent_devices'] ?? 0);
        if ($maxSite > 0 && $activeSiteDevices >= $maxSite) {
            return [
                'allowed' => false,
                'reason' => "Site concurrency limit reached for {$location} ({$activeSiteDevices}/{$maxSite} concurrent devices active).",
                'site_local_time' => $localStr,
                'timezone' => $tzName,
                'override_used' => false,
            ];
        }

        // 5. Global max concurrent locations
        $maxLocs = (int) ($rule['max_concurrent_locations'] ?? 0);
        if ($maxLocs > 0 && $activeLocationsCount >= $maxLocs) {
            return [
                'allowed' => false,
                'reason' => "Global concurrent location limit reached ({$activeLocationsCount}/{$maxLocs} sites active).",
                'site_local_time' => $localStr,
                'timezone' => $tzName,
                'override_used' => false,
            ];
        }

        return [
            'allowed' => true,
            'reason' => "Within site maintenance window ({$localStr}).",
            'site_local_time' => $localStr,
            'timezone' => $tzName,
            'override_used' => false,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        if (! $this->ensureTable()) {
            return [];
        }
        $out = [];
        foreach (DB::table(self::TABLE)->orderBy('location_pattern')->get() as $row) {
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    /** @param array<string,mixed> $rule @return array<string,mixed> */
    public function upsert(array $rule): array
    {
        if (! $this->ensureTable()) {
            throw new RuntimeException('Site calendar table is unavailable.');
        }
        $clean = self::validateRule($rule);
        $now = now();
        $payload = [
            'location_pattern' => $clean['location_pattern'],
            'timezone' => $clean['timezone'],
            'allowed_days' => $clean['allowed_days'],
            'allowed_start_hour' => $clean['allowed_start_hour'],
            'allowed_end_hour' => $clean['allowed_end_hour'],
            'blackout_periods' => json_encode($clean['blackout_periods'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'max_concurrent_devices' => $clean['max_concurrent_devices'],
            'max_concurrent_locations' => $clean['max_concurrent_locations'],
            'critical_infrastructure' => $clean['critical_infrastructure'],
            'notes' => $clean['notes'],
            'updated_at' => $now,
        ];

        $existing = DB::table(self::TABLE)->where('location_pattern', $clean['location_pattern'])->first();
        if ($existing !== null) {
            DB::table(self::TABLE)->where('id', $existing->id)->update($payload);
            $id = (int) $existing->id;
        } else {
            $payload['created_at'] = $now;
            $id = (int) DB::table(self::TABLE)->insertGetId($payload);
        }
        $row = DB::table(self::TABLE)->where('id', $id)->first();

        return $row !== null ? $this->hydrate($row) : ($clean + ['id' => $id]);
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
        $bo = is_string($row->blackout_periods ?? null) ? json_decode($row->blackout_periods, true) : [];

        return [
            'id' => (int) ($row->id ?? 0),
            'location_pattern' => (string) ($row->location_pattern ?? ''),
            'timezone' => (string) ($row->timezone ?? 'UTC'),
            'allowed_days' => (string) ($row->allowed_days ?? 'Mon,Tue,Wed,Thu,Fri,Sat,Sun'),
            'allowed_start_hour' => (int) ($row->allowed_start_hour ?? 0),
            'allowed_end_hour' => (int) ($row->allowed_end_hour ?? 24),
            'blackout_periods' => is_array($bo) ? $bo : [],
            'max_concurrent_devices' => (int) ($row->max_concurrent_devices ?? 0),
            'max_concurrent_locations' => (int) ($row->max_concurrent_locations ?? 0),
            'critical_infrastructure' => ! empty($row->critical_infrastructure),
            'notes' => (string) ($row->notes ?? ''),
        ];
    }
}
