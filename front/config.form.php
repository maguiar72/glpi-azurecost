<?php

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Azurecost\Config;
use GlpiPlugin\Azurecost\Cost;

Session::checkRight(Config::RIGHT, UPDATE);

if (isset($_POST['update'])) {
    Config::save($_POST);
    Session::addMessageAfterRedirect(__('Settings saved.', 'azurecost'), false, INFO);
    Html::back();
}

global $CFG_GLPI;

Html::header(Config::title(), '', Config::menuSection(), Cost::class);
TemplateRenderer::getInstance()->display('@azurecost/config.html.twig', [
    'title' => Config::title(),
    'p' => Config::forForm(),
    'status' => \GlpiPlugin\Azurecost\Collector::status(),
    'schedule' => \GlpiPlugin\Azurecost\Collector::schedule(),
    'weekdays' => [1 => __('Monday'), 2 => __('Tuesday'), 3 => __('Wednesday'), 4 => __('Thursday'), 5 => __('Friday'), 6 => __('Saturday'), 7 => __('Sunday')],
    'timezones' => ['' => sprintf(__('GLPI time zone (%s)', 'azurecost'), (string) ($CFG_GLPI['timezone'] ?? '') ?: date_default_timezone_get())]
        + array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers()),
    'subscriptions' => \GlpiPlugin\Azurecost\Db::select(
        \GlpiPlugin\Azurecost\Db::SUBSCRIPTIONS,
        [\GlpiPlugin\Azurecost\Db::col('subscription_id', 'id'), 'name'],
        [],
        ['ORDER' => ['name']]
    ),
    'demo' => ['active' => \GlpiPlugin\Azurecost\Demo::active(), 'real' => \GlpiPlugin\Azurecost\Demo::hasRealData()],
    'js_url' => Cost::url('js/azurecost-config.js') . '?v=' . PLUGIN_AZURECOST_VERSION,
    'css_url' => Cost::url('css/azurecost.css') . '?v=' . PLUGIN_AZURECOST_VERSION,
    'boot_json' => json_encode([
        'admin' => Cost::url('ajax/admin.php'),
        't' => [
            'testing' => __('Testing…', 'azurecost'),
            'failed' => __('Connection failed', 'azurecost'),
            'stage_settings' => __('settings', 'azurecost'),
            'stage_authentication' => __('authentication', 'azurecost'),
            'stage_subscriptions' => __('listing subscriptions', 'azurecost'),
            'costs_ok' => __('costs readable', 'azurecost'),
            'costs_denied' => __('no permission to read costs', 'azurecost'),
            'costs_unknown' => __('could not check now', 'azurecost'),
            'costs_skipped' => __('not checked', 'azurecost'),
            'state_off' => __('not enabled', 'azurecost'),
            'all_hint' => __('No subscription ticked: every enabled subscription is collected, including new ones.', 'azurecost'),
            'some_hint' => __('%s subscription(s) ticked: only these are collected.', 'azurecost'),
            'confirm_replace' => __('This replaces the collected data with fictitious data. Continue?', 'azurecost'),
            'confirm_cancel' => __('Stop the collection in progress?', 'azurecost'),
            'confirm_full' => __('Collect the whole history again?', 'azurecost'),
            'error' => __('Error', 'azurecost'),
            'unsaved' => __('Save the settings to apply the selection.', 'azurecost'),
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
    'has_secret' => \GlpiPlugin\Azurecost\Collector::secret() !== '',
    'secret_from_env' => (string) getenv(\GlpiPlugin\Azurecost\Collector::ENV_SECRET) !== '',
    'sections' => [
        'management' => __('Management'), 'tools' => __('Tools'), 'assets' => __('Assets'), 'admin' => __('Administration'),
    ],
    'panel_url' => Cost::url(),
    'version' => \GlpiPlugin\Azurecost\Version::status(),
    'import_url' => Cost::url('front/import.form.php'),
    'entity_rows' => \GlpiPlugin\Azurecost\Entities::rows(),
    'entities_url' => Cost::url('front/entities.form.php'),
    'upload_limit' => (string) ini_get('upload_max_filesize'),
    'profiles' => array_filter([
        (int) Config::get('profile_viewer_id') ? Dropdown::getDropdownName('glpi_profiles', (int) Config::get('profile_viewer_id')) : null,
        (int) Config::get('profile_admin_id') ? Dropdown::getDropdownName('glpi_profiles', (int) Config::get('profile_admin_id')) : null,
    ]),
]);
Html::footer();
