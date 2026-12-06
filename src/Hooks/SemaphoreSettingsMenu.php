<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Hooks;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Semaphore\SemaphoreServiceProvider;

/**
 * Adds "Semaphore Settings" directly under Overview -> Plugins for LibreNMS admins.
 */
final class SemaphoreSettingsMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-settings';

    public function authorize(User $user): bool
    {
        if (! SemaphoreServiceProvider::isEnabled()) {
            return false;
        }

        // PluginManager::call(MenuEntryHook::class) resolves User from the container
        // (an empty User instance) rather than Auth::user(), so check Gate::allows().
        return $user->exists
            ? Gate::forUser($user)->allows('plugin.admin')
            : Gate::allows('plugin.admin');
    }

    /** @return array<string,mixed> */
    public function data(): array
    {
        return [];
    }
}
