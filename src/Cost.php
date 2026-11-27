<?php

namespace GlpiPlugin\Azurecost;

use CommonGLPI;
use Session;

/**
 * Menu entry and access right of the panel.
 * READ shows the panel; UPDATE allows editing budgets and commitments.
 */
class Cost extends CommonGLPI
{
    public static string $rightname = 'plugin_azurecost_cost';

    public static function getTypeName($nb = 0)
    {
        return Config::title();
    }

    public static function getMenuName()
    {
        return Config::title();
    }

    public static function getIcon()
    {
        return 'ti ti-cloud-dollar';
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight(self::$rightname, READ);
    }

    public static function canUpdate(): bool
    {
        return (bool) Session::haveRight(self::$rightname, UPDATE);
    }

    public static function url(string $file = 'front/dashboard.php'): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/azurecost/' . $file;
    }

    public static function getMenuContent()
    {
        if (!self::canView()) {
            return false;
        }
        $menu = [
            'title' => self::getMenuName(),
            'page'  => '/plugins/azurecost/front/dashboard.php',
            'icon'  => self::getIcon(),
            'links' => [],
        ];
        if (Session::haveRight(Config::RIGHT, UPDATE)) {
            $menu['links']['<i class="ti ti-settings"></i> ' . __('Settings', 'azurecost')] = '/plugins/azurecost/front/config.form.php';
        }
        return $menu;
    }
}
