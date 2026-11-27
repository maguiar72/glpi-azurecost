<?php

namespace GlpiPlugin\Azurecost;

use CommonGLPI;
use Contract;
use Glpi\Application\View\TemplateRenderer;
use NumberFormatter;

/** "Azure Cost" tab on the GLPI Contract: commitments linked to the contract and their balance. */
class ContractTab extends CommonGLPI
{
    public static string $rightname = 'plugin_azurecost_cost';

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Contract || !$item->getID() || !Cost::canView()) {
            return '';
        }
        $n = countElementsInTable(Db::COMMITMENTS, ['contracts_id' => $item->getID()]);
        return self::createTabEntry(Config::title(), $n, null, Cost::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Contract && Cost::canView()) {
            echo self::render($item);
        }
        return true;
    }

    /** Suggested commitment for a contract: its dates and the sum of its costs. */
    public static function suggestion(Contract $contract): array
    {
        $start = $contract->fields['begin_date'] ?: null;
        $months = (int) ($contract->fields['duration'] ?? 0);
        $end = ($start && $months > 0) ? date('Y-m-d', strtotime("{$start} +{$months} months -1 day")) : null;
        $amount = (float) Db::value('SELECT COALESCE(SUM(`cost`),0) FROM `glpi_contractcosts` WHERE `contracts_id` = ?', [$contract->getID()]);
        $name = trim((string) $contract->fields['name'] . (empty($contract->fields['num']) ? '' : ' (' . $contract->fields['num'] . ')'));
        return ['name' => $name, 'amount' => $amount > 0 ? $amount : null, 'start' => $start, 'end' => $end];
    }

    public static function render(Contract $contract): string
    {
        $currency = Query::currency();
        $fmt = new NumberFormatter((string) ($_SESSION['glpilanguage'] ?? 'en_GB'), NumberFormatter::CURRENCY);
        $money = static fn ($v): string => $v === null ? '—' : (string) $fmt->formatCurrency((float) $v, $currency);
        $all = Query::commitmentList($currency);
        $linked = array_values(array_filter($all, static fn ($c) => $c['contracts_id'] === (int) $contract->getID()));
        foreach ($linked as &$c) {
            foreach (['amount', 'consumed', 'balance', 'monthly_average'] as $k) {
                $c[$k . '_txt'] = $money($c[$k]);
            }
            $c['slack_txt'] = $c['slack_at_end'] === null ? null : $money(abs($c['slack_at_end']));
            foreach (['start', 'end', 'runs_out'] as $k) {
                $c[$k . '_txt'] = $c[$k] ? \Html::convDate($c[$k]) : null;
            }
        }
        unset($c);
        return TemplateRenderer::getInstance()->render('@azurecost/contracttab.html.twig', [
            'contract_id' => (int) $contract->getID(),
            'linked' => $linked,
            'free' => array_values(array_filter($all, static fn ($c) => !$c['contracts_id'])),
            'suggestion' => self::suggestion($contract),
            'can_edit' => Cost::canUpdate() && $contract->canUpdateItem(),
            'action' => Cost::url('front/commitment.form.php'),
            'panel_url' => Cost::url() . '#budget',
            'css_url' => Cost::url('css/azurecost.css') . '?v=' . PLUGIN_AZURECOST_VERSION,
        ]);
    }
}
