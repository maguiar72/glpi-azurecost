<?php

namespace GlpiPlugin\Azurecost;

use CommonDBTM;
use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use NumberFormatter;

/** "Azure Cost" tab on computers, appliances, network equipment and database instances. */
class AssetTab extends CommonGLPI
{
    public static string $rightname = 'plugin_azurecost_cost';

    private static function applies(CommonGLPI $item): bool
    {
        return $item instanceof CommonDBTM && in_array($item::class, Link::TYPES, true) && $item->getID() > 0 && Cost::canView();
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!self::applies($item)) {
            return '';
        }
        $n = countElementsInTable(Db::LINKS, ['itemtype' => $item::class, 'items_id' => $item->getID()]);
        return self::createTabEntry(Config::title(), $n, null, Cost::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (self::applies($item)) {
            echo self::render($item);
        }
        return true;
    }

    public static function render(CommonDBTM $item): string
    {
        $currency = Query::currency();
        $fmt = new NumberFormatter((string) ($_SESSION['glpilanguage'] ?? 'en_GB'), NumberFormatter::CURRENCY);
        $since = date('Y-m-01', strtotime(date('Y-m-01') . ' -11 months'));
        $linked = Db::rows(
            'SELECT l.`resource`, COALESCE(SUM(r.`amount`),0) v FROM `' . Db::LINKS . '` l
             LEFT JOIN `' . Db::RESOURCES . '` r ON r.`resource` = l.`resource` AND r.`currency` = ? AND r.`month` >= ?
             WHERE l.`itemtype` = ? AND l.`items_id` = ? GROUP BY l.`resource` ORDER BY v DESC',
            [$currency, $since, $item::class, $item->getID()]
        );
        $can_edit = Cost::canUpdate() && $item->can($item->getID(), UPDATE);
        // shortcut: a plain select lists every unlinked resource; switch to a searched dropdown if it reaches thousands
        $free = !$can_edit ? [] : Db::rows(
            'SELECT r.`resource`, MAX(r.`resource_group`) grp FROM `' . Db::RESOURCES . '` r
             LEFT JOIN `' . Db::LINKS . '` l ON l.`resource` = r.`resource`
             WHERE l.`id` IS NULL AND r.`resource` LIKE ? GROUP BY r.`resource`',
            ['/%']
        );
        $free = array_map(static fn ($r) => ['id' => $r['resource'], 'label' => Link::shortName($r['resource']) . ' (' . $r['grp'] . ')'], $free);
        usort($free, static fn ($a, $b) => strnatcasecmp($a['label'], $b['label']));

        return TemplateRenderer::getInstance()->render('@azurecost/assettab.html.twig', [
            'itemtype' => $item::class,
            'items_id' => (int) $item->getID(),
            'linked' => array_map(static fn ($r) => [
                'id' => $r['resource'], 'name' => Link::shortName($r['resource']),
                'cost' => (string) $fmt->formatCurrency((float) $r['v'], $currency),
            ], $linked),
            'total' => (string) $fmt->formatCurrency(array_sum(array_column($linked, 'v')), $currency),
            'free' => $free,
            'can_edit' => $can_edit,
            'action' => Cost::url('front/link.form.php'),
            'css_url' => Cost::url('css/azurecost.css') . '?v=' . PLUGIN_AZURECOST_VERSION,
        ]);
    }
}
