<?php

namespace GlpiPlugin\Azurecost;

use CommonDBTM;
use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use NumberFormatter;

/** "Azure Cost" tab on computers, appliances, network equipment and database instances. */
class AssetTab extends Compat\GlpiItem
{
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
        $names = array_column(Db::select(Db::LINKS, ['resource'], ['itemtype' => $item::class, 'items_id' => $item->getID()]), 'resource');
        // a resource of a subscription that the user may not see is not shown, even when linked to a visible asset
        $hidden = Entities::hidden();
        if ($names && $hidden) {
            $out = array_map('strtolower', array_column(Db::select(Db::RESOURCES, ['resource'], ['resource' => $names, 'scope' => $hidden]), 'resource'));
            $names = array_values(array_filter($names, static fn ($n) => !in_array(strtolower($n), $out, true)));
        }
        $sums = $names ? Db::select(
            Db::RESOURCES,
            ['resource', 'currency', Db::agg('SUM', 'amount', 'v')],
            ['resource' => $names, ['month' => ['>=', $since]]],
            ['GROUPBY' => ['resource', 'currency']]
        ) : [];
        $linked = [];
        foreach ($names as $name) {
            $found = array_filter($sums, static fn ($s) => strcasecmp($s['resource'], $name) === 0);
            // a linked resource without cost in the period is still listed
            array_push($linked, ...($found ?: [['resource' => $name, 'currency' => null, 'v' => '0']]));
        }
        usort($linked, static fn ($a, $b) => (float) $b['v'] <=> (float) $a['v']);
        $money = static fn (float $v, ?string $c): string => (string) $fmt->formatCurrency($v, $c ?? $currency);
        $totals = [];
        foreach ($linked as $r) {
            $c = $r['currency'] ?? $currency;
            $totals[$c] = ($totals[$c] ?? 0) + (float) $r['v'];
        }
        $can_edit = Cost::canUpdate() && $item->can($item->getID(), UPDATE);
        // shortcut: a plain select lists every unlinked resource; switch to a searched dropdown if it reaches thousands
        $taken = array_flip(array_map('strtolower', array_column(Db::select(Db::LINKS, ['resource']), 'resource')));
        $free = !$can_edit ? [] : array_filter(Db::select(
            Db::RESOURCES,
            ['resource', Db::agg('MAX', 'resource_group', 'grp'), Db::agg('MAX', 'provider', 'provider')],
            ['OR' => ['provider' => ['<>', 'azure'], 'resource' => ['LIKE', '/%']]] + Entities::criteria(),
            ['GROUPBY' => ['resource']]
        ), static fn ($r) => !isset($taken[strtolower($r['resource'])]));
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
