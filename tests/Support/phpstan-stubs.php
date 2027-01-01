<?php

declare(strict_types=1);

namespace {
    if (! function_exists('config')) {
        /** @return mixed */
        function config(?string $key = null, mixed $default = null) { return $default; }
    }
    if (! function_exists('env')) {
        /** @return mixed */
        function env(string $key, mixed $default = null) { return $default; }
    }
    if (! function_exists('now')) {
        /** @return mixed */
        function now() { return ''; }
    }
    if (! function_exists('app')) {
        /** @return mixed */
        function app(?string $abstract = null, array $parameters = []) { return null; }
    }
    if (! function_exists('abort')) {
        function abort(int $code, string $message = '', array $headers = []): never { throw new \RuntimeException($message, $code); }
    }
    if (! function_exists('abort_unless')) {
        function abort_unless(bool $boolean, int $code, string $message = '', array $headers = []): void {}
    }
    if (! function_exists('response')) {
        /** @return mixed */
        function response(mixed $content = '', int $status = 200, array $headers = []) { return null; }
    }
    if (! function_exists('route')) {
        function route(string $name, mixed $parameters = [], bool $absolute = true): string { return ''; }
    }
    if (! function_exists('redirect')) {
        /** @return mixed */
        function redirect(?string $to = null, int $status = 302, array $headers = [], ?bool $secure = null) { return null; }
    }
    if (! function_exists('view')) {
        /** @return mixed */
        function view(?string $view = null, array $data = [], array $mergeData = []) { return null; }
    }
    if (! function_exists('auth')) {
        /** @return mixed */
        function auth(?string $guard = null) { return null; }
    }
}

namespace Illuminate\Routing {
    if (! class_exists(Route::class)) {
        class Route
        {
            public function getName(): ?string { return null; }
        }
    }
}

namespace App\Models {
    use Illuminate\Database\Eloquent\Model;

    if (! class_exists(Device::class)) {
        /**
         * @property int $device_id
         * @property string $hostname
         * @property string|null $ip
         * @property string|null $overwrite_ip
         * @property int $status
         * @property int $disabled
         * @property string|null $os
         * @property string|null $hardware
         * @property string|null $version
         * @property string|null $last_polled
         * @property string|null $last_discovered
         * @property int|null $location_id
         * @property mixed $location
         * @property int|null $uptime
         */
        class Device extends Model {}
    }
    if (! class_exists(DeviceGroup::class)) {
        class DeviceGroup extends Model {}
    }
    if (! class_exists(User::class)) {
        /**
         * @property int $user_id
         * @property string $username
         * @property bool|int $enabled
         */
        class User extends Model {}
    }
    if (! class_exists(Eventlog::class)) {
        class Eventlog extends Model
        {
            public static function log(string $text, mixed $device = null, ?string $type = null, mixed $severity = null, ?string $reference = null): void {}
        }
    }
    if (! class_exists(AlertSchedule::class)) {
        class AlertSchedule extends Model {}
    }
    if (! class_exists(Plugin::class)) {
        class Plugin extends Model {}
    }
}

namespace App\Plugins\Hooks {
    if (! class_exists(MenuEntryHook::class)) {
        abstract class MenuEntryHook
        {
            public string $view = '';
        }
    }
    if (! class_exists(SettingsHook::class)) {
        abstract class SettingsHook
        {
            public string $view = '';
            /** @param array<string,mixed> $settings @return array<string,mixed> */
            public function data(array $settings = []): array { return []; }
        }
    }
}

namespace LibreNMS\Interfaces\Plugins\Hooks {
    if (! interface_exists(DeviceOverviewHook::class)) {
        interface DeviceOverviewHook {}
    }
}

namespace LibreNMS\Interfaces\UI {
    if (! interface_exists(DeviceTab::class)) {
        interface DeviceTab {}
    }
}

namespace Illuminate\Console {
    if (! class_exists(Command::class)) {
        abstract class Command
        {
            public const SUCCESS = 0;
            public const FAILURE = 1;
            /** @var string */
            protected $signature = '';
            /** @var string */
            protected $description = '';
            public function info(string $string, mixed $verbosity = null): void {}
            public function warn(string $string, mixed $verbosity = null): void {}
            public function error(string $string, mixed $verbosity = null): void {}
            public function line(string $string, ?string $style = null, mixed $verbosity = null): void {}
        }
    }
}

namespace Illuminate\Auth\Access {
    if (! class_exists(Gate::class)) {
        class Gate
        {
            public function allows(string $ability, mixed $arguments = []): bool { return false; }
            public function denies(string $ability, mixed $arguments = []): bool { return true; }
            public function authorize(string $ability, mixed $arguments = []): mixed { return null; }
            public function forUser(mixed $user): self { return $this; }
        }
    }
}
