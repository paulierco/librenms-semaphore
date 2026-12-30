<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore;

use App\View\Components\Device\PageTabs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\Hooks\SettingsHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Semaphore\Console\Commands\SemaphoreRolloutTickCommand;
use LibreNMS\Plugins\Semaphore\Hooks\DeviceOverview;
use LibreNMS\Plugins\Semaphore\Hooks\SemaphoreMenu;
use LibreNMS\Plugins\Semaphore\Hooks\SemaphoreSettings;
use LibreNMS\Plugins\Semaphore\Hooks\SemaphoreSettingsMenu;
use LibreNMS\Plugins\Semaphore\Services\SettingsService;
use LibreNMS\Plugins\Semaphore\Tabs\SemaphoreTab;

final class SemaphoreServiceProvider extends ServiceProvider
{
    public const NAME = 'semaphore';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/semaphore.php', self::NAME);
    }

    public function boot(PluginManagerInterface $plugins): void
    {
        SettingsService::hydrateConfig();

        $this->loadViewsFrom(__DIR__.'/../resources/views', self::NAME);
        $this->app['view']->addLocation(__DIR__.'/../resources/views');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (config('semaphore.device_tab', true) && class_exists(PageTabs::class) && $plugins->pluginEnabled(self::NAME)) {
            self::registerDeviceTab();
        }

        if (config('semaphore.overview_panel', false) && interface_exists(DeviceOverviewHook::class)) {
            $plugins->publishHook(self::NAME, DeviceOverviewHook::class, DeviceOverview::class);
        }

        if (class_exists(\App\Plugins\Hooks\MenuEntryHook::class) && interface_exists(MenuEntryHook::class)) {
            $plugins->publishHook(self::NAME, MenuEntryHook::class, SemaphoreMenu::class);
            $plugins->publishHook(self::NAME, MenuEntryHook::class, SemaphoreSettingsMenu::class);
        }

        if (class_exists(\App\Plugins\Hooks\SettingsHook::class) && interface_exists(SettingsHook::class)) {
            $plugins->publishHook(self::NAME, SettingsHook::class, SemaphoreSettings::class);
        }

        // 4.10 Persistent background deployment & automatic post-run validation via Laravel Scheduler (`schedule:run`)
        if ($this->app->runningInConsole() && class_exists(SemaphoreRolloutTickCommand::class)) {
            $this->commands([SemaphoreRolloutTickCommand::class]);
        }
        if (((bool) config('semaphore.background_rollouts', true) || (bool) config('semaphore.auto_validation', true)) && class_exists(Schedule::class)) {
            $this->app->booted(function (): void {
                try {
                    $schedule = $this->app->make(Schedule::class);
                    $schedule->command('semaphore:rollout-tick')
                        ->everyMinute()
                        ->withoutOverlapping(5)
                        ->onOneServer();
                } catch (\Throwable) {
                }
            });
        }
    }

    /**
     * Insert the Automation tab immediately before Notes in LibreNMS 26.x.
     */
    public static function registerDeviceTab(): void
    {
        if (! property_exists(PageTabs::class, 'tabsClasses')) {
            return;
        }

        $tabs = PageTabs::$tabsClasses;
        if (isset($tabs['semaphore'])) {
            return;
        }

        $updated = [];
        $inserted = false;
        foreach ($tabs as $slug => $controller) {
            if ($slug === 'notes') {
                $updated['semaphore'] = SemaphoreTab::class;
                $inserted = true;
            }
            $updated[$slug] = $controller;
        }
        if (! $inserted) {
            $updated['semaphore'] = SemaphoreTab::class;
        }
        PageTabs::$tabsClasses = $updated;
    }

    public static function isEnabled(?PluginManagerInterface $plugins = null): bool
    {
        if ($plugins !== null) {
            return $plugins->pluginEnabled(self::NAME);
        }
        if (class_exists(\Illuminate\Container\Container::class) && interface_exists(PluginManagerInterface::class)) {
            $container = \Illuminate\Container\Container::getInstance();
            if ($container->bound(PluginManagerInterface::class)) {
                return $container->make(PluginManagerInterface::class)->pluginEnabled(self::NAME);
            }
        }

        return true;
    }

    public static function isConfigured(): bool
    {
        $rawProject = trim((string) config('semaphore.project_id', '0'));
        $hasProject = strtolower($rawProject) === 'auto'
            || Services\SemaphorePolicy::configuredProjectIds($rawProject) !== [];

        return trim((string) config('semaphore.url', '')) !== ''
            && trim((string) config('semaphore.token', '')) !== ''
            && $hasProject;
    }
}
