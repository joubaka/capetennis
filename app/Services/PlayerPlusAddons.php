<?php

namespace App\Services;

use Illuminate\Support\Facades\{DB, Schema};

/** Central catalogue. Environment delivery permissions remain the hard upper bound. */
final class PlayerPlusAddons
{
    public const DEFINITIONS = [
        'morning_digest' => ['name' => 'Morning email digest', 'description' => 'New public events, information changes and unread announcements, from the morning check.', 'config' => 'plus_morning_digest.delivery_enabled', 'environment' => 'PLUS_MORNING_DIGEST_ENABLED', 'service' => PlusMorningDigestService::class],
        'event_updates' => ['name' => 'Entered-event updates', 'description' => 'Relevant public draws, schedules, announcements and event information after ten unchanged minutes.', 'config' => 'plus_event_updates.delivery_enabled', 'environment' => 'PLUS_EVENT_UPDATES_ENABLED', 'service' => PlusEventUpdateService::class],
        'draw_notifications' => ['name' => 'Draw publication notices (legacy)', 'description' => 'The earlier draw-only channel is superseded whenever the entered-event update tables are installed, even if entered-event delivery is disabled.', 'config' => 'publication_notifications.delivery_enabled', 'environment' => 'PLUS_PUBLICATION_MAIL_ENABLED', 'service' => PlusPublicationNotificationService::class],
    ];

    public static function settingKey(string $addon): string
    {
        if (! isset(self::DEFINITIONS[$addon])) throw new \InvalidArgumentException('Unknown Plus add-on.');
        return 'player_plus_addon_'.$addon;
    }

    /** Read fresh even in long-lived workers so switching off suppresses pending delivery. */
    public function enabled(string $addon): bool
    {
        $definition = self::DEFINITIONS[$addon] ?? null;
        if (! $definition || ! config($definition['config'])) return false;
        try {
            if (! Schema::hasTable('site_settings')) return false;
            $value = DB::table('site_settings')->where('key', self::settingKey($addon))->value('value');
            // Unconfigured installations retain their explicitly configured environment behavior.
            return $value === null || (string) $value === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    public function catalogue(): array
    {
        $items = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $configured = null;
            $settingsReady = $ready = $superseded = false;
            try {
                $settingsReady = Schema::hasTable('site_settings');
                if ($settingsReady) $configured = DB::table('site_settings')->where('key', self::settingKey($key))->value('value');
                $ready = $settingsReady && app($definition['service'])->ready()
                    && app(PlusDigestPreferences::class)->ready()
                    && \App\Services\Performance\PlayerPlusService::ready()
                    && ($key !== 'event_updates' || Schema::hasTable('plus_event_update_baselines'));
                $superseded = $key === 'draw_notifications' && app(PlusEventUpdateService::class)->ready();
            } catch (\Throwable) {
                $settingsReady = $ready = false;
            }
            $items[$key] = $definition + ['configured' => $configured, 'permitted' => (bool) config($definition['config']),
                'enabled' => $this->enabled($key), 'schema_ready' => $ready, 'settings_ready' => $settingsReady, 'superseded' => $superseded];
        }
        return $items;
    }
}
