<?php

/**
 * Azure Cost plugin for GLPI.
 *
 * Dashboard of Microsoft Azure spending (Cost Management data): daily cost by service,
 * subscription and resource group, month-over-month variation, resources and tags, budgets,
 * prepaid commitments (credit balance), Azure Advisor savings and data-collection coverage.
 *
 * License: MIT (see LICENSE).
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Azurecost\Alert;
use GlpiPlugin\Azurecost\AssetTab;
use GlpiPlugin\Azurecost\Link;
use GlpiPlugin\Azurecost\Config;
use GlpiPlugin\Azurecost\ContractTab;
use GlpiPlugin\Azurecost\Cost;
use GlpiPlugin\Azurecost\ProfileTab;

define('PLUGIN_AZURECOST_VERSION', '0.7.2');
define('PLUGIN_AZURECOST_MIN_GLPI', '11.0.0');
define('PLUGIN_AZURECOST_MAX_GLPI', '12.0.99');

function plugin_init_azurecost(): void
{
    global $PLUGIN_HOOKS;

    if (defined(Hooks::class . '::CSRF_COMPLIANT')) {
        $PLUGIN_HOOKS[constant(Hooks::class . '::CSRF_COMPLIANT')]['azurecost'] = true;
    }

    // lets glpi:security:changekey re-encrypt the secret on a key rotation (reads keep calling decrypt())
    $PLUGIN_HOOKS[Hooks::SECURED_CONFIGS]['azurecost'] = ['client_secret'];

    $plugin = new Plugin();
    if (!$plugin->isActivated('azurecost')) {
        return;
    }

    Plugin::registerClass(ProfileTab::class, ['addtabon' => ['Profile']]);
    Plugin::registerClass(ContractTab::class, ['addtabon' => [Contract::class]]);
    Plugin::registerClass(AssetTab::class, ['addtabon' => Link::TYPES]);
    Plugin::registerClass(Alert::class, ['notificationtemplates_types' => true]);

    if (Session::getLoginUserID()) {
        if (Session::haveRight(Cost::$rightname, READ)) {
            $PLUGIN_HOOKS[Hooks::MENU_TOADD]['azurecost'] = [Config::menuSection() => Cost::class];
        }
        if (Session::haveRight(Config::RIGHT, UPDATE)) {
            $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['azurecost'] = 'front/config.form.php';
        }
    }
}

function plugin_version_azurecost(): array
{
    return [
        'name'         => 'Azure Cost',
        'version'      => PLUGIN_AZURECOST_VERSION,
        'author'       => 'Marcos Aguiar',
        'license'      => 'MIT',
        'homepage'     => 'https://github.com/maguiar72/glpi-azurecost',
        'requirements' => [
            'glpi' => ['min' => PLUGIN_AZURECOST_MIN_GLPI, 'max' => PLUGIN_AZURECOST_MAX_GLPI],
            'php'  => ['min' => '8.2', 'exts' => ['json' => ['required' => true]]],
        ],
    ];
}

function plugin_azurecost_check_prerequisites(): bool
{
    return true;
}

function plugin_azurecost_check_config(): bool
{
    return true;
}
