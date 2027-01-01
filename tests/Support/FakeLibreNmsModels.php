<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

if (! class_exists(Device::class)) {
    /**
     * Minimal LibreNMS Device Eloquent model double for SQLite E2E tests.
     * Replicates LibreNMS's `getIpAttribute()` accessor which decodes packed binary
     * `devices.ip` (`inet_pton`) back to dotted-quad / IPv6 text (`inet_ntop`).
     *
     * @property int $device_id
     * @property string $hostname
     * @property string|null $ip
     * @property int $status
     * @property int $disabled
     * @property string $os
     * @property string $version
     * @property string|null $last_polled
     * @property string|null $last_ping
     * @property string|null $last_discovered
     */
    class Device extends Model
    {
        protected $table = 'devices';
        protected $primaryKey = 'device_id';
        public $timestamps = false;
        protected $guarded = [];

        public function getIpAttribute(mixed $value): ?string
        {
            if ($value === null || $value === '') {
                return null;
            }
            $str = (string) $value;
            $len = strlen($str);
            if ($len === 4 || $len === 16) {
                $decoded = @inet_ntop($str);
                if ($decoded !== false) {
                    return $decoded;
                }
            }

            return $str;
        }

        public function isUnderMaintenance(): bool
        {
            return false;
        }

        /**
         * Minimal LibreNMS hasAccess scope double for SQLite controller tests.
         *
         * @param \Illuminate\Database\Eloquent\Builder<self> $query
         * @return \Illuminate\Database\Eloquent\Builder<self>
         */
        public function scopeHasAccess(mixed $query, mixed $user = null): mixed
        {
            return $query;
        }

        public function location(): mixed
        {
            return $this->belongsTo(Location::class, 'location_id', 'id');
        }
    }
}

if (! class_exists(Location::class)) {
    class Location extends Model
    {
        protected $table = 'locations';
        protected $primaryKey = 'id';
        public $timestamps = false;
        protected $guarded = [];
    }
}

if (! class_exists(Plugin::class)) {
    /**
     * Minimal LibreNMS Plugin Eloquent model double for SQLite tests.
     *
     * @property int $plugin_id
     * @property string $plugin_name
     * @property int $plugin_active
     * @property array<string,mixed>|null $settings
     */
    class Plugin extends Model
    {
        protected $table = 'plugins';
        protected $primaryKey = 'plugin_id';
        public $timestamps = false;
        protected $guarded = [];
        protected $casts = [
            'settings' => 'array',
        ];
    }
}
