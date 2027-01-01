<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Hooks;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Semaphore\Services\SettingsService;

/**
 * Native LibreNMS Plugin Admin -> Settings hook for Semaphore.
 */
final class SemaphoreSettings extends \App\Plugins\Hooks\SettingsHook
{
    public string $view = 'hooks.settings-panel';

    public function authorize(User $user): bool
    {
        return $user->exists
            ? Gate::forUser($user)->allows('plugin.admin')
            : Gate::allows('plugin.admin');
    }

    /** @return array<string,mixed> */
    public function data(array $settings = []): array
    {
        $user = function_exists('auth') ? auth()->user() : null;

        return app(SettingsService::class)->viewData(is_object($user) ? $user : null) + ['embedded' => true];
    }
}
