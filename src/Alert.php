<?php

namespace GlpiPlugin\Azurecost;

use CommonDBTM;
use NotificationEvent;
use NumberFormatter;
use Plugin;

/**
 * An alert raised by the plugin (budget exceeded or at risk, commitment at risk or depleted,
 * collection problem). One row per situation; it stays active while the situation holds and is
 * the item GLPI notifications are sent for (event "alert").
 */
class Alert extends CommonDBTM
{
    public static string $rightname = 'plugin_azurecost_cost';

    public const KINDS = ['budget_over', 'budget_risk', 'commitment_depleted', 'commitment_risk', 'collection_problem'];

    public static function getTypeName($nb = 0)
    {
        return __('Azure Cost alert', 'azurecost');
    }

    public static function getIcon()
    {
        return 'ti ti-alert-triangle';
    }

    private static function money(float $value, string $currency): string
    {
        global $CFG_GLPI;
        $fmt = new NumberFormatter((string) ($CFG_GLPI['language'] ?? 'en_GB'), NumberFormatter::CURRENCY);
        return (string) $fmt->formatCurrency($value, $currency);
    }

    /** Situations that hold right now: "kind|key" => [title, message]. */
    public static function current(): array
    {
        global $CFG_GLPI;

        Plugin::loadLang('azurecost', (string) ($CFG_GLPI['language'] ?? 'en_GB'));
        $cfg = Config::all();
        $currency = Query::currency();
        $found = [];

        if ($cfg['alert_budget']) {
            foreach (Query::budgetList($currency) as $b) {
                if (!in_array($b['status'], ['over', 'risk'], true)) {
                    continue;
                }
                $name = $b['k'] === '*' ? __('Total (all subscriptions)', 'azurecost') : $b['name'];
                $found["budget_{$b['status']}|{$b['k']}"] = $b['status'] === 'over'
                    ? [
                        sprintf(__('Azure budget exceeded: %s', 'azurecost'), $name),
                        sprintf(
                            __('Spent this month %1$s, above the monthly target of %2$s (%3$s%%). Projection for the month: %4$s.', 'azurecost'),
                            self::money($b['spent'], $currency),
                            self::money((float) $b['target'], $currency),
                            $b['pct'],
                            self::money($b['projection'], $currency)
                        ),
                    ]
                    : [
                        sprintf(__('Azure budget at risk: %s', 'azurecost'), $name),
                        sprintf(
                            __('The projection for the month is %1$s, above the monthly target of %2$s. Spent so far: %3$s.', 'azurecost'),
                            self::money($b['projection'], $currency),
                            self::money((float) $b['target'], $currency),
                            self::money($b['spent'], $currency)
                        ),
                    ];
            }
        }
        if ($cfg['alert_commitment']) {
            foreach (Query::commitmentList($currency) as $c) {
                if ($c['status'] === 'depleted') {
                    $found["commitment_depleted|{$c['id']}"] = [
                        sprintf(__('Azure commitment depleted: %s', 'azurecost'), $c['name']),
                        sprintf(
                            __('Consumed %1$s of %2$s. The balance is exhausted.', 'azurecost'),
                            self::money($c['consumed'], $currency),
                            self::money($c['amount'], $currency)
                        ),
                    ];
                } elseif ($c['status'] === 'risk') {
                    $found["commitment_risk|{$c['id']}"] = [
                        sprintf(__('Azure commitment may run out early: %s', 'azurecost'), $c['name']),
                        sprintf(
                            __('Balance %1$s, monthly average %2$s: at this rate it runs out on %3$s, before the end of the term (%4$s).', 'azurecost'),
                            self::money($c['balance'], $currency),
                            self::money($c['monthly_average'], $currency),
                            (string) $c['runs_out'],
                            (string) $c['end']
                        ),
                    ];
                }
            }
        }
        if ($cfg['alert_collection']) {
            foreach (Query::coverage([])['coverage'] as $s) {
                if (in_array($s['status'], ['warning', 'error'], true)) {
                    $found["collection_problem|{$s['id']}"] = [
                        sprintf(__('Azure cost collection problem: %s', 'azurecost'), $s['subscription']),
                        (string) ($s['reason'] ?? ''),
                    ];
                }
            }
            $last = Db::row('SELECT `status`, `error` FROM `' . Db::COLLECTIONS . "` WHERE `mode` <> 'focus' ORDER BY `id` DESC LIMIT 1");
            if ($last && $last['status'] === 'error') {
                $found['collection_problem|*'] = [
                    __('Azure cost collection failed', 'azurecost'),
                    mb_substr((string) $last['error'], 0, 300),
                ];
            }
        }
        return $found;
    }

    /**
     * Compares the current situations with the stored alerts: new ones are created and notified,
     * the ones that no longer hold are closed, and the ones that persist are notified again
     * after "renotify_days" (0 = only once).
     * @return array{new:int,closed:int,repeated:int,active:int}
     */
    public static function evaluate(): array
    {
        global $DB;

        $result = ['new' => 0, 'closed' => 0, 'repeated' => 0, 'active' => 0];
        if (!Config::int('alerts_enabled')) {
            return $result;
        }
        $current = self::current();
        $now = date('Y-m-d H:i:s');
        $renotify = Config::int('renotify_days');
        $alert = new self();
        $seen = [];
        foreach ($alert->find(['is_active' => 1]) as $row) {
            $id = "{$row['kind']}|{$row['subject']}";
            if (!isset($current[$id])) {
                $DB->update(self::getTable(), ['is_active' => 0, 'date_mod' => $now], ['id' => $row['id']]);
                $result['closed']++;
                continue;
            }
            $seen[$id] = true;
            [$title, $message] = $current[$id];
            $update = ['name' => mb_substr($title, 0, 255), 'message' => $message, 'date_mod' => $now];
            $again = $renotify > 0 && strtotime((string) $row['date_notified']) < strtotime("-{$renotify} days");
            if ($again) {
                $update['date_notified'] = $now;
            }
            $DB->update(self::getTable(), $update, ['id' => $row['id']]);
            if ($again && $alert->getFromDB($row['id'])) {
                NotificationEvent::raiseEvent('alert', $alert);
                $result['repeated']++;
            }
        }
        foreach ($current as $id => [$title, $message]) {
            if (isset($seen[$id])) {
                continue;
            }
            [$kind, $subject] = explode('|', $id, 2);
            $new = new self();
            $new_id = $new->add([
                'name' => mb_substr($title, 0, 255), 'kind' => $kind, 'subject' => mb_substr($subject, 0, 255), 'message' => $message,
                'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 1, 'date_notified' => $now,
            ]);
            if ($new_id && $new->getFromDB($new_id)) {
                NotificationEvent::raiseEvent('alert', $new);
                $result['new']++;
            }
        }
        $result['active'] = countElementsInTable(self::getTable(), ['is_active' => 1]);
        return $result;
    }

    /** Active alerts for the panel. */
    public static function active(): array
    {
        return Db::rows('SELECT `id`, `kind`, `name`, `message`, `date_creation`, `date_notified` FROM `' . self::getTable()
            . '` WHERE `is_active` = 1 ORDER BY `date_creation` DESC');
    }
}
