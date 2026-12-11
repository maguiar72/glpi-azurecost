<?php

namespace GlpiPlugin\Azurecost;

/**
 * Plugin settings (GLPI configuration context "plugin:azurecost").
 * Nothing about a specific organisation is hard-coded: titles, labels, currency, limits and
 * the menu position are all settings.
 */
final class Config
{
    public const CONTEXT = 'plugin:azurecost';
    public const RIGHT = 'plugin_azurecost_config';
    public const MENU_SECTIONS = ['management', 'tools', 'assets', 'admin'];

    /** Internal keys (not shown in the settings form). */
    public const INTERNAL = ['profile_viewer_id', 'profile_admin_id', 'client_secret', 'collector_state', 'collector_request'];

    public static function defaults(): array
    {
        return [
            'panel_title'       => '',     // empty = translated plugin name
            'organization'      => '',     // subtitle, e.g. the organisation name
            'tenant'            => '',     // Azure tenant (id or domain): shown in the header and used by the collector
            'footer_note'       => '',
            'version_check'     => 1,      // 0 = never ask GitHub for the latest release
            'back_url'          => '',     // optional "back" button (e.g. an intranet portal)
            'back_label'        => '',
            'menu_section'      => 'management',
            'currency'          => '',     // empty = the currency with the largest total
            'top_services'      => 15,
            'top_groups'        => 15,
            'top_resources'     => 50,
            'top_tag_values'    => 50,
            'variation_items'   => 10,
            'trend_items'       => 8,
            'trend_months'      => 6,
            'average_months'    => 3,      // closed months used for the commitment burn rate
            'collections_shown' => 8,
            'refresh_seconds'   => 60,     // 0 disables the automatic refresh of the panel
            // collector
            'client_id'         => '',     // application (client) id of the app registration
            'client_secret'     => '',     // encrypted with the GLPI key; the AZURECOST_CLIENT_SECRET variable overrides it
            'scopes'            => '',     // comma separated; empty = every enabled subscription visible to the application
            'tags'              => '',     // comma separated tag keys; empty = the first ones found
            'max_tag_keys'      => 6,
            'mandatory_tags'    => '',     // comma separated tag keys every resource should have; empty = not checked
            'backfill_months'   => 12,
            'refresh_days'      => 35,
            'collect_enabled'   => 1,      // 0 = paused: nothing is collected until it is resumed
            'collect_days'      => '1,2,3,4,5,6,7',   // 1 = Monday ... 7 = Sunday
            'collect_hours'     => '3',    // hours of the day (0-23), in the schedule time zone
            'timezone'          => '',     // time zone of the schedule; empty = the GLPI one
            'time_budget'       => 120,    // seconds of work per execution of the automatic action
            'request_pause'     => 1,      // seconds between pages of the cost API
            // alerts (sent through GLPI notifications, event "alert" of the item "Azure Cost alert")
            'alerts_enabled'    => 1,
            'alert_budget'      => 1,
            'alert_commitment'  => 1,
            'alert_collection'  => 1,
            'renotify_days'     => 7,      // 0 = notify only once per situation
            'collector_state'   => '',
            'collector_request' => '',
            'profile_viewer_id' => 0,
            'profile_admin_id'  => 0,
        ];
    }

    /** Integer settings: key => [min, max]. */
    public static function ranges(): array
    {
        return [
            'top_services' => [1, 100], 'top_groups' => [1, 100], 'top_resources' => [1, 500],
            'top_tag_values' => [1, 500], 'variation_items' => [1, 100], 'trend_items' => [1, 50],
            'trend_months' => [2, 24], 'average_months' => [1, 12], 'collections_shown' => [1, 100],
            'refresh_seconds' => [0, 3600], 'max_tag_keys' => [1, 20], 'backfill_months' => [1, 60],
            'refresh_days' => [1, 120], 'collect_enabled' => [0, 1], 'time_budget' => [10, 3000], 'request_pause' => [0, 30],
            'version_check' => [0, 1], 'alerts_enabled' => [0, 1], 'alert_budget' => [0, 1], 'alert_commitment' => [0, 1], 'alert_collection' => [0, 1], 'renotify_days' => [0, 365],
        ];
    }

    public static function all(): array
    {
        $values = \Config::getConfigurationValues(self::CONTEXT) + self::defaults();
        foreach (self::ranges() as $key => [$min, $max]) {
            $values[$key] = max($min, min($max, (int) $values[$key]));
        }
        return $values;
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key] ?? null;
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    /** Validates and stores the values posted by the settings form. */
    public static function save(array $input): void
    {
        $new = [];
        // checkbox groups: when the form was shown and nothing is ticked, the browser sends nothing
        if (!empty($input['_schedule'])) {
            $input += ['collect_days' => [], 'collect_hours' => []];
        }
        foreach (self::defaults() as $key => $default) {
            if (!array_key_exists($key, $input) || in_array($key, self::INTERNAL, true)) {
                continue;
            }
            $value = is_string($input[$key]) ? trim($input[$key]) : $input[$key];
            if (isset(self::ranges()[$key])) {
                [$min, $max] = self::ranges()[$key];
                $value = max($min, min($max, (int) $value));
            } elseif ($key === 'collect_days' || $key === 'collect_hours') {
                [$min, $max] = $key === 'collect_days' ? [1, 7] : [0, 23];
                $items = is_array($value) ? $value : explode(',', (string) $value);
                $items = array_unique(array_filter(array_map('intval', array_filter($items, static fn ($v) => trim((string) $v) !== '')), static fn ($v) => $v >= $min && $v <= $max));
                sort($items);
                $value = implode(',', $items);
            } elseif ($key === 'timezone') {
                $value = in_array((string) $value, \DateTimeZone::listIdentifiers(), true) ? (string) $value : '';
            } elseif ($key === 'menu_section') {
                $value = in_array($value, self::MENU_SECTIONS, true) ? $value : 'management';
            } elseif ($key === 'currency') {
                $value = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $value));
                $value = strlen($value) === 3 ? $value : '';
            } elseif ($key === 'back_url') {
                $value = preg_match('#^(https?://|/)#i', (string) $value) ? (string) $value : '';
            } else {
                $value = mb_substr((string) $value, 0, 500);
            }
            $new[$key] = $value;
        }
        // the secret is write-only: an empty field keeps the stored one
        $secret = is_string($input['client_secret'] ?? null) ? trim($input['client_secret']) : '';
        if ($secret !== '') {
            $new['client_secret'] = $secret;   // the core encrypts it (Hooks::SECURED_CONFIGS)
        } elseif (!empty($input['client_secret_clear'])) {
            $new['client_secret'] = '';
        }
        if ($new) {
            \Config::setConfigurationValues(self::CONTEXT, $new);
        }
    }

    /** Settings for the form: never includes the secret or the internal state. */
    public static function forForm(): array
    {
        return array_diff_key(self::all(), array_flip(['client_secret', 'collector_state', 'collector_request']));
    }

    public static function menuSection(): string
    {
        $section = (string) (\Config::getConfigurationValues(self::CONTEXT, ['menu_section'])['menu_section'] ?? '');
        return in_array($section, self::MENU_SECTIONS, true) ? $section : 'management';
    }

    public static function title(): string
    {
        $title = (string) self::get('panel_title');
        return $title !== '' ? $title : __('Azure Cost', 'azurecost');
    }
}
