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
        // each resource in the currency its cloud bills
        $linked = Db::rows(
            'SELECT l.`resource`, r.`currency`, COALESCE(SUM(r.`amount`),0) v FROM `' . Db::LINKS . '` l
             LEFT JOIN `' . Db::RESOURCES . '` r ON r.`resource` = l.`resource` AND r.`month` >= ?
             WHERE l.`itemtype` = ? AND l.`items_id` = ? GROUP BY l.`resource`, r.`currency` ORDER BY v DESC',
            [$since, $item::class, $item->getID()]
        );
        $money = static fn (float $v, ?string $c): string => (string) $fmt->formatCurrency($v, $c ?? $currency);
        $totals = [];
        foreach ($linked as $r) {
            $c = $r['currency'] ?? $currency;
            $totals[$c] = ($totals[$c] ?? 0) + (float) $r['v'];
        }
        $can_edit = Cost::canUpdate() && $item->can($item->getID(), UPDATE);
        // shortcut: a plain select lists every unlinked resource; switch to a searched dropdown if it reaches thousands
        $free = !$can_edit ? [] : Db::rows(
            'SELECT r.`resource`, MAX(r.`resource_group`) grp, MAX(r.`provider`) provider FROM `' . Db::RESOURCES . '` r
             LEFT JOIN `' . Db::LINKS . '` l ON l.`resource` = r.`resource`
             WHERE l.`id` IS NULL AND (r.`provider` <> ? OR r.`resource` LIKE ?) GROUP BY r.`resource`',
            ['azure', '/%']
        );
        $free = array_map(static fn ($r) => ['id' => $r['resource'], 'label' => Link::shortName($r['resource'])
            . ' (' . ($r['provider'] === 'azure' ? $r['grp'] : Focus::providerName($r['provider'])) . ')'], $free);
        usort($free, static fn ($a, $b) => strnatcasecmp($a['label'], $b['label']));

        return TemplateRenderer::getInstance()->render('@azurecost/assettab.html.twig', [
            'itemtype' => $item::class,
            'items_id' => (int) $item->getID(),
            'linked' => array_map(static fn ($r) => [
                'id' => $r['resource'], 'name' => Link::shortName($r['resource']),
                'cost' => $money((float) $r['v'], $r['currency']),
            ], $linked),
            'total' => implode(' + ', array_map(static fn ($c, $v) => $money($v, $c), array_keys($totals), $totals)) ?: $money(0.0, null),
            'free' => $free,
            'can_edit' => $can_edit,
            'action' => Cost::url('front/link.form.php'),
            'css_url' => Cost::url('css/azurecost.css') . '?v=' . PLUGIN_AZURECOST_VERSION,
        ]);
    }
}
