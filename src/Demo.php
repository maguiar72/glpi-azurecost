<?php

namespace GlpiPlugin\Azurecost;

use DateTimeImmutable;

/**
 * Fictitious, deterministic data to evaluate the panel without Azure credentials
 * (and for the self-test of the plugin). Collections are flagged with mode "demo",
 * which makes the panel show a warning banner.
 */
final class Demo
{
    private const SERVICES = [
        'Virtual Machines' => 38, 'Storage' => 14, 'Azure SQL Database' => 22, 'Azure App Service' => 12,
        'Azure Kubernetes Service' => 18, 'Bandwidth' => 5, 'Key Vault' => 1.5, 'Log Analytics' => 9,
        'Microsoft Defender for Cloud' => 7, 'Azure OpenAI' => 16,
    ];
    private const SUBSCRIPTIONS = [
        '00000000-0000-0000-0000-000000000001' => ['Demo - Production', ['rg-systems', 'rg-data', 'rg-network'], 1.0],
        '00000000-0000-0000-0000-000000000002' => ['Demo - Staging', ['rg-staging', 'rg-tests'], 0.4],
    ];

    /** True when the data shown is the demonstration set. */
    public static function active(): bool
    {
        return (int) Db::value('SELECT COUNT(*) FROM `' . Db::COLLECTIONS . "` WHERE `mode` = 'demo'") > 0;
    }

    /** True when there is collected or imported (non-demo) data. */
    public static function hasRealData(): bool
    {
        return (int) Db::value('SELECT COUNT(*) FROM `' . Db::COLLECTIONS . "` WHERE `mode` <> 'demo'") > 0;
    }

    /** Removes the demonstration data (does nothing when the data is real). */
    public static function clear(): bool
    {
        if (!self::active() || self::hasRealData()) {
            return false;
        }
        Db::atomic(static function (): void {
            global $DB;
            foreach (Db::COLLECTED as $table) {
                $DB->doQuery("DELETE FROM `{$table}`");
            }
        });
        return true;
    }

    /**
     * Replaces all collected data with $months of fictitious history; returns the number of cost rows.
     * With $transaction = false the caller owns the transaction (used by the self-test, which rolls back).
     */
    public static function load(int $months = 14, string $currency = 'USD', bool $transaction = true): int
    {
        global $DB;

        $today = new DateTimeImmutable('today');
        $start = $today->modify('first day of this month')->modify('-' . max(1, $months - 1) . ' months');
        $uid = static fn (...$p): string => sha1(implode('|', $p));
        $rnd = static fn (string $seed): float => hexdec(substr(md5($seed), 0, 7)) / 0xFFFFFFF;

        $costs = $resources = $tags = $amortized = $inventory = [];
        $by_month = [];
        for ($d = $start; $d <= $today; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            $month = $d->format('Y-m-01');
            $age = $start->diff($d)->days / 30;
            foreach (self::SUBSCRIPTIONS as $sid => [$name, $groups, $factor]) {
                $scope = '/subscriptions/' . $sid;
                foreach (self::SERVICES as $service => $base) {
                    $weekend = (int) $d->format('N') >= 6 ? 0.55 : 1.0;
                    $v = round($base * $factor * $weekend * (0.8 + 0.4 * $rnd("{$day}|{$sid}|{$service}")) * (1 + 0.012 * $age), 2);
                    $group = $groups[(int) floor($rnd("g|{$sid}|{$service}") * count($groups)) % count($groups)];
                    $costs[] = [$uid($day, $scope, $name, $service, $group, $currency), $day, $scope, $name, $service, $group, $currency, $v];
                    $by_month[$month][$sid][$service] = ($by_month[$month][$sid][$service] ?? 0) + $v;
                }
            }
        }
        foreach ($by_month as $month => $subs) {
            foreach ($subs as $sid => $services) {
                [$name, $groups] = self::SUBSCRIPTIONS[$sid];
                $scope = '/subscriptions/' . $sid;
                $total = array_sum($services);
                foreach ($services as $service => $v) {
                    $slug = strtolower(str_replace(' ', '-', $service));
                    $rid = "{$scope}/resourcegroups/{$groups[0]}/providers/microsoft.demo/" . str_replace('-', '', $slug) . "/demo-{$slug}-01";
                    $resources[] = [$uid($month, $scope, $rid, $currency), $month, $scope, $name, $rid, $service, $groups[0], $currency, $v];
                    // fictitious tags: every other service lacks the owner
                    $inventory[$rid] = [$uid($scope, $rid), $scope, $name, $rid, json_encode(strlen($service) % 2 ? ['system' => 'erp'] : ['system' => 'portal', 'owner' => 'demo.user'])];
                    $amortized[] = [$uid($month, $scope, $service, $currency), $month, $scope, $name, $service, $currency, round($v * 0.97, 2)];
                }
                foreach (['system' => ['erp' => 0.35, 'portal' => 0.2], 'environment' => ['production' => 0.6]] as $key => $values) {
                    foreach ($values as $value => $share) {
                        $tags[] = [$uid($month, $scope, $key, $value, $currency), $month, $scope, $name, $key, $value, $currency, round($total * $share, 2)];
                    }
                }
            }
        }

        if ($transaction) {
            $DB->beginTransaction();
        }
        try {
            foreach (Db::COLLECTED as $table) {
                $DB->doQuery("DELETE FROM `{$table}`");
            }
            $n = Db::insertMany(Db::COSTS, ['uid', 'day', 'scope', 'subscription', 'service', 'resource_group', 'currency', 'amount'], $costs);
            Db::insertMany(Db::RESOURCES, ['uid', 'month', 'scope', 'subscription', 'resource', 'service', 'resource_group', 'currency', 'amount'], $resources);
            Db::insertMany(Db::TAGS, ['uid', 'month', 'scope', 'subscription', 'tag_key', 'tag_value', 'currency', 'amount'], $tags);
            Db::insertMany(Db::INVENTORY, ['uid', 'scope', 'subscription', 'resource', 'tags'], array_values($inventory));
            Db::insertMany(Db::AMORTIZED, ['uid', 'month', 'scope', 'subscription', 'service', 'currency', 'amount'], $amortized);
            $now = date('Y-m-d H:i:s');
            foreach (self::SUBSCRIPTIONS as $sid => [$name]) {
                $scope = '/subscriptions/' . $sid;
                Db::insertMany(Db::SUBSCRIPTIONS, ['subscription_id', 'name'], [[$sid, $name]]);
                Db::insertMany(Db::SCOPE_STATUS, ['scope', 'last_ok', 'row_count'], [[$scope, $now, intdiv(count($costs), 2)]]);
                Db::insertMany(Db::EXTRA_STATUS, ['scope', 'kind', 'last_ok'], array_map(
                    static fn ($k) => [$scope, $k, $now],
                    ['resources', 'tags', 'amortized', 'advisor', 'inventory']
                ));
                Db::insertMany(Db::RECOMMENDATIONS, ['uid', 'recommendation', 'scope', 'subscription', 'type', 'sku', 'impact', 'problem',
                    'resource', 'term', 'quantity', 'annual_savings', 'monthly_savings', 'currency'], [[
                        $uid('demo', $scope), 'demo-' . substr($sid, -1), $scope, $name, 'SavingsPlan', 'Compute', 'High',
                        'Consider a savings plan for compute to save over pay-as-you-go', null, 'P1Y', '1', 1200.0, 100.0, $currency,
                    ]]);
            }
            Db::insertMany(Db::COLLECTIONS, ['date_start', 'date_end', 'mode', 'status', 'row_count'], [[$now, $now, 'demo', 'ok', $n]]);
            if ($transaction) {
                $DB->commit();
            }
        } catch (\Throwable $e) {
            if ($transaction) {
                $DB->rollBack();
            }
            throw $e;
        }
        return $n;
    }
}
