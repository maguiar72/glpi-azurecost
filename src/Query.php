<?php

namespace GlpiPlugin\Azurecost;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Read side of the panel: every method returns plain arrays (sent as JSON by ajax/data.php).
 * Array keys are part of the contract with public/js/azurecost.js.
 */
final class Query
{
    // ------------------------------------------------------------------ helpers
    private static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today');
    }

    private static function firstOfMonth(DateTimeImmutable $d, int $shift = 0): DateTimeImmutable
    {
        $first = $d->modify('first day of this month');
        return $shift === 0 ? $first : $first->modify(sprintf('%+d months', $shift));
    }

    private static function date(string $value): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$d || $d->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('invalid date');
        }
        return $value;
    }

    private static function str(array $q, string $key, int $max = 255): string
    {
        $value = $q[$key] ?? '';
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    /** [from, to] of the request; defaults to the current month. */
    private static function period(array $q): array
    {
        $today = self::today();
        $from = self::str($q, 'from') ?: self::firstOfMonth($today)->format('Y-m-d');
        $to = self::str($q, 'to') ?: $today->format('Y-m-d');
        return [self::date($from), self::date($to)];
    }

    private static function provider(array $q): string
    {
        return self::str($q, 'provider', 40);
    }

    /** The asked one; else the configured one (if the provider has it); else the largest, Azure first. */
    public static function currency(array $q = []): string
    {
        $asked = strtoupper(self::str($q, 'currency', 10));
        if ($asked !== '') {
            return $asked;
        }
        $provider = self::provider($q);
        $fixed = (string) Config::get('currency');
        if ($fixed !== '' && ($provider === '' || Db::exists(Db::COSTS, array_merge(['provider' => Db::lit($provider), 'currency' => $fixed], Entities::criteria())))) {
            return $fixed;
        }
        $top = Db::value(
            Db::COSTS,
            'currency',
            array_merge($provider === '' ? [] : ['provider' => Db::lit($provider)], Entities::criteria()),
            ['GROUPBY' => ['currency'], 'ORDER' => [Db::expr("MAX(`provider` = 'azure') DESC"), Db::expr('SUM(`amount`) DESC')]]
        );
        return $top ?: 'USD';
    }

    /** WHERE entries for the subscription (or account) named by the user. */
    private static function subFilter(string $subscription): array
    {
        return $subscription === '' ? [] : ['subscription' => Db::lit($subscription)];
    }

    /** WHERE entries for the subscription (or account) and the provider chosen in the panel. */
    private static function filter(array $q): array
    {
        $provider = self::provider($q);
        return self::subFilter(self::str($q, 'subscription')) + ($provider === '' ? [] : ['provider' => Db::lit($provider)]) + Entities::criteria();
    }

    private static function f(mixed $v, int $decimals = 2): float
    {
        return round((float) $v, $decimals);
    }

    private static function pct(float $now, float $before): ?float
    {
        return $before != 0.0 ? round(($now / $before - 1) * 100, 1) : null;
    }

    // shortcut: subscriptions are told apart by name; equal names in two providers add up when no provider is chosen
    private static function subscriptions(string $provider = '', string $currency = ''): array
    {
        $where = array_filter(['provider' => Db::lit($provider), 'currency' => $currency], static fn ($v) => $v !== '') + Entities::criteria();
        return array_column(Db::select(Db::COSTS, [Db::col('subscription', 's')], $where, ['DISTINCT' => true, 'ORDER' => ['s']]), 's');
    }

    private static function lastCollections(): array
    {
        // imports of files are listed with the collections but are not "the last collection"
        $last = Db::row(Db::COLLECTIONS, [], ['mode' => ['<>', 'focus']], ['ORDER' => ['id DESC']]);
        $ok = Db::value(Db::COLLECTIONS, 'date_end', ['status' => ['ok', 'partial']], ['ORDER' => ['id DESC']]);
        return [$last, Collector::local($ok)];
    }

    // ------------------------------------------------------------------ endpoints
    public static function state(array $q): array
    {
        [$last, $ok] = self::lastCollections();
        $provider = self::provider($q);
        $currency = self::currency($q);
        $currencies = array_column(Db::select(
            Db::COSTS,
            [Db::col('currency', 'c')],
            array_merge($provider === '' ? [] : ['provider' => Db::lit($provider)], Entities::criteria()),
            ['DISTINCT' => true, 'ORDER' => ['c']]
        ), 'c');
        return [
            'mode' => $last['mode'] ?? null,
            'collecting' => Collector::state() !== null || Collector::requested(),
            'progress' => Collector::progress(),
            'paused' => Collector::paused(),
            'empty' => !Db::exists(Db::COLLECTIONS),
            // the log of the collections is global: whoever sees only some entities gets its outline
            'last_collection' => $last && Entities::restricted() ? array_intersect_key($last, array_flip(['id', 'mode', 'status', 'date_start', 'date_end'])) : $last,
            'last_collection_ok' => $ok,
            'subscriptions' => self::subscriptions($provider),
            'providers' => array_map(
                static fn ($r) => ['k' => $r['p'], 'name' => Focus::providerName($r['p'])],
                Db::select(Db::COSTS, [Db::col('provider', 'p')], Entities::criteria(), ['DISTINCT' => true, 'ORDER' => ['p']])
            ),
            'currencies' => $currencies,
            'other_currencies' => array_values(array_diff($currencies, [$currency])),
            'currency' => $currency,
        ];
    }

    public static function data(array $q): array
    {
        [$from, $to] = self::period($q);
        $currency = self::currency($q);
        $filter = self::filter($q);
        // budgets, commitments and their alerts are kept in the default currency
        $default = $currency === self::currency();
        $where = array_merge(['currency' => $currency], $filter, Db::between('day', $from, $to));
        $sum = Db::agg('SUM', 'amount', 'v');

        $series = static fn (array $rows) => array_map(static fn ($r) => ['k' => $r['k'], 'v' => self::f($r['v'])], $rows);
        $group = static fn (string $column, ?int $limit = null) => $series(Db::select(
            Db::COSTS,
            [Db::col($column, 'k'), $sum],
            $where,
            ['GROUPBY' => [$column], 'ORDER' => ['v DESC']] + ($limit ? ['LIMIT' => $limit] : [])
        ));

        $by_day = $series(Db::select(Db::COSTS, [Db::col('day', 'k'), $sum], $where, ['GROUPBY' => ['day'], 'ORDER' => ['day']]));
        // months ignore the period but respect the filters
        $by_month = $series(Db::select(
            Db::COSTS,
            [Db::month('day', 'k'), $sum],
            array_merge(['currency' => $currency], $filter),
            ['GROUPBY' => ['k'], 'ORDER' => ['k']]
        ));

        return [
            'from' => $from, 'to' => $to, 'currency' => $currency,
            'total' => self::f(Db::value(Db::COSTS, $sum, $where)),
            'days' => count($by_day),
            'by_day' => $by_day, 'by_month' => $by_month,
            'by_service' => $group('service', Config::int('top_services')),
            'by_subscription' => $group('subscription'),
            'by_group' => $group('resource_group', Config::int('top_groups')),
            'alerts' => $default ? self::alerts($currency) : null,
            'commitments' => $default && in_array(self::provider($q), ['', 'azure'], true) ? self::commitmentList($currency) : [],
        ];
    }

    public static function detail(array $q): array
    {
        return array_intersect_key(
            self::data($q),
            array_flip(['from', 'to', 'currency', 'by_service', 'by_subscription', 'by_group'])
        );
    }

    /** Current month against the same stretch of the previous month (up to yesterday). */
    private static function monthVariation(string $currency, array $filter): array
    {
        $cut = self::today()->modify('-1 day');
        $start = self::firstOfMonth($cut);
        $prev_end = $start->modify('-1 day');
        $prev_start = self::firstOfMonth($prev_end);
        $prev_cut = $prev_start->setDate(
            (int) $prev_start->format('Y'),
            (int) $prev_start->format('n'),
            min((int) $cut->format('j'), (int) $prev_end->format('j'))
        );

        $sum = static function (string $column, DateTimeImmutable $a, DateTimeImmutable $b) use ($currency, $filter): array {
            $rows = Db::select(
                Db::COSTS,
                [Db::col($column, 'k'), Db::agg('SUM', 'amount', 'v')],
                array_merge(['currency' => $currency], $filter, Db::between('day', $a->format('Y-m-d'), $b->format('Y-m-d'))),
                ['GROUPBY' => [$column]]
            );
            return array_column($rows, 'v', 'k');
        };
        $compare = static function (string $column, ?int $limit = null) use ($sum, $start, $cut, $prev_start, $prev_cut): array {
            $now = $sum($column, $start, $cut);
            $before = $sum($column, $prev_start, $prev_cut);
            $items = [];
            foreach (array_keys($now + $before) as $k) {
                $a = self::f($now[$k] ?? 0);
                $b = self::f($before[$k] ?? 0);
                if ($a == 0.0 && $b == 0.0) {
                    continue;
                }
                $items[] = ['k' => (string) $k, 'current' => $a, 'previous' => $b, 'delta' => round($a - $b, 2), 'pct' => self::pct($a, $b)];
            }
            usort($items, static fn ($x, $y) => abs($y['delta']) <=> abs($x['delta']));
            return $limit ? array_slice($items, 0, $limit) : $items;
        };

        return [
            'current' => [$start->format('Y-m-d'), $cut->format('Y-m-d')],
            'previous' => [$prev_start->format('Y-m-d'), $prev_cut->format('Y-m-d')],
            'service' => $compare('service', Config::int('variation_items')),
            'subscription' => $compare('subscription'),
        ];
    }

    /** Last closed months by service/group: monthly series and change of the last closed month. */
    private static function trend(string $currency, array $filter, string $column): array
    {
        $n = Config::int('trend_months');
        $today = self::today();
        $months = [];
        for ($i = $n; $i >= 1; $i--) {
            $months[] = self::firstOfMonth($today, -$i)->format('Y-m');
        }
        $rows = Db::select(
            Db::COSTS,
            [Db::col($column, 'k'), Db::month('day', 'm'), Db::agg('SUM', 'amount', 'v')],
            array_merge(['currency' => $currency], $filter, [
                ['day' => ['>=', $months[0] . '-01']],
                ['day' => ['<', self::firstOfMonth($today)->format('Y-m-d')]],
            ]),
            ['GROUPBY' => [$column, 'm']]
        );
        $series = [];
        foreach ($rows as $r) {
            $series[$r['k']] ??= array_fill_keys($months, 0.0);
            $series[$r['k']][$r['m']] = (float) $r['v'];
        }
        $items = [];
        foreach ($series as $k => $by_month) {
            $v = array_map(static fn ($x) => round($x, 2), array_values($by_month));
            $last = $v[count($v) - 1];
            $before = $v[count($v) - 2];
            $items[] = ['k' => (string) $k, 'series' => $v, 'total' => round(array_sum($v), 2),
                'last' => $last, 'previous' => $before, 'pct' => self::pct($last, $before)];
        }
        usort($items, static fn ($x, $y) => $y['total'] <=> $x['total']);
        return ['months' => $months, 'items' => array_slice($items, 0, Config::int('trend_items'))];
    }

    /** Each of the last 12 months against the same month of the previous year. */
    private static function yearly(string $currency, array $filter): array
    {
        $today = self::today();
        $first = self::firstOfMonth($today, -11);
        $totals = array_column(Db::select(
            Db::COSTS,
            [Db::month('day', 'm'), Db::agg('SUM', 'amount', 'v')],
            array_merge(['currency' => $currency], $filter, [['day' => ['>=', $first->modify('-1 year')->format('Y-m-d')]]]),
            ['GROUPBY' => ['m']]
        ), 'v', 'm');
        $out = [];
        for ($i = 0; $i < 12; $i++) {
            $m = $first->modify("+{$i} months");
            $k = $m->format('Y-m');
            $a = self::f($totals[$k] ?? 0);
            $b = self::f($totals[$m->modify('-1 year')->format('Y-m')] ?? 0);
            $out[] = ['k' => $k, 'current' => $a, 'previous' => $b, 'delta' => round($a - $b, 2),
                'pct' => self::pct($a, $b), 'partial' => $k === $today->format('Y-m')];
        }
        return $out;
    }

    public static function variation(array $q): array
    {
        $filter = self::filter($q);
        $currency = self::currency($q);
        return [
            'currency' => $currency,
            'month' => self::monthVariation($currency, $filter),
            'services' => self::trend($currency, $filter, 'service'),
            'groups' => self::trend($currency, $filter, 'resource_group'),
            'yearly' => self::yearly($currency, $filter),
        ];
    }

    /** Monthly target per subscription (and total, key "*"): month spend, projection, status. */
    public static function budgetList(string $currency): array
    {
        $today = self::today();
        $start = self::firstOfMonth($today)->format('Y-m-d');
        $cut = $today->modify('-1 day');
        $days_in_month = (int) $today->format('t');
        $targets = array_column(Db::select(Db::BUDGETS, ['subscription', 'amount']), 'amount', 'subscription');
        $out = [];
        // the total of every subscription is shown only to who sees them all
        foreach (array_merge(Entities::restricted() ? [] : ['*'], self::subscriptions('', $currency)) as $key) {
            $base = array_merge(['currency' => $currency], self::subFilter($key === '*' ? '' : $key), Entities::criteria());
            $spent = (float) Db::value(Db::COSTS, Db::agg('SUM', 'amount', 'v'), array_merge($base, [['day' => ['>=', $start]]]));
            $projection = $spent;
            if ($cut->format('Y-m-d') >= $start) {
                $until = (float) Db::value(Db::COSTS, Db::agg('SUM', 'amount', 'v'), array_merge($base, Db::between('day', $start, $cut->format('Y-m-d'))));
                $projection = max($spent, $until / (int) $cut->format('j') * $days_in_month);
            }
            $target = isset($targets[$key]) ? (float) $targets[$key] : null;
            $status = !$target ? 'none' : ($spent > $target ? 'over' : ($projection > $target ? 'risk' : 'ok'));
            $out[] = [
                'k' => $key, 'name' => $key === '*' ? null : $key, 'target' => $target,
                'spent' => round($spent, 2), 'projection' => round($projection, 2), 'status' => $status,
                'pct' => $target ? round($spent / $target * 100, 1) : null,
                'pct_projection' => $target ? round($projection / $target * 100, 1) : null,
            ];
        }
        return $out;
    }

    public static function budgets(array $q): array
    {
        $currency = self::currency($q);
        return ['currency' => $currency, 'budgets' => self::budgetList($currency)];
    }

    /**
     * Prepaid commitments (e.g. Azure Prepayment credits): amount minus the cost collected since
     * the start date, burn rate of the last closed months and the estimated exhaustion date.
     */
    public static function commitmentList(string $currency): array
    {
        // they count the cost of every subscription: shown only to who sees them all
        if (Entities::restricted()) {
            return [];
        }
        $today = self::today();
        $this_month = self::firstOfMonth($today);
        $avg_months = Config::int('average_months');
        $azure = ['provider' => 'azure', 'currency' => $currency];
        $first_day = Db::value(Db::COSTS, Db::agg('MIN', 'day', 'v'), $azure);
        $out = [];
        $contracts = [];
        foreach (Db::select(Db::COMMITMENTS, [], [], ['ORDER' => ['date_start', 'id']]) as $c) {
            $amount = (float) $c['amount'];
            $start = $c['date_start'] ?: $first_day;
            $floor = $start ?: '1970-01-01';
            $consumed = (float) Db::value(Db::COSTS, Db::agg('SUM', 'amount', 'v'), array_merge($azure, [['day' => ['>=', $floor]]]));
            $recent = Db::select(
                Db::COSTS,
                [Db::month('day', 'm'), Db::agg('SUM', 'amount', 'v')],
                array_merge($azure, [
                    ['day' => ['>=', self::firstOfMonth($today, -$avg_months)->format('Y-m-d')]],
                    ['day' => ['<', $this_month->format('Y-m-d')]],
                    ['day' => ['>=', $floor]],
                ]),
                ['GROUPBY' => ['m']]
            );
            $average = $recent ? array_sum(array_column($recent, 'v')) / count($recent) : 0.0;
            $balance = $amount - $consumed;
            $end = $c['date_end'] ? new DateTimeImmutable($c['date_end']) : null;
            $runs_out = ($balance > 0 && $average > 0)
                ? $today->modify('+' . (int) ($balance / $average * 30.4375) . ' days')->format('Y-m-d') : null;
            $slack = null;
            $months = null;
            if ($end) {
                $days_left = max((int) $today->diff($end)->format('%r%a'), 0);
                $slack = $balance - $average * $days_left / 30.4375;
                if ($c['date_start']) {
                    $months = max((int) round((new DateTimeImmutable($c['date_start']))->diff($end)->days / 30.4375), 1);
                }
            }
            $contracts_id = (int) ($c['contracts_id'] ?? 0);
            // the panel right does not give access to contracts: name and link only for who may read this one
            $visible = $contracts_id && (new \Contract())->can($contracts_id, READ);
            $out[] = [
                'id' => (int) $c['id'], 'name' => $c['name'], 'amount' => round($amount, 2),
                'contracts_id' => $contracts_id,
                'contract' => $visible ? ($contracts[$contracts_id] ??= (string) \Dropdown::getDropdownName('glpi_contracts', $contracts_id)) : null,
                'contract_url' => $visible ? \Contract::getFormURLWithID($contracts_id) : null,
                'start' => $start, 'start_set' => (bool) $c['date_start'], 'end' => $c['date_end'], 'months' => $months,
                'consumed' => round($consumed, 2), 'balance' => round($balance, 2),
                'pct' => $amount > 0 ? round($consumed / $amount * 100, 1) : 0.0,
                'monthly_average' => round($average, 2), 'average_months' => $avg_months,
                'runs_out' => $runs_out, 'slack_at_end' => $slack === null ? null : round($slack, 2),
                'status' => $balance <= 0 ? 'depleted' : ($slack !== null && $slack < 0 ? 'risk' : 'ok'),
            ];
        }
        return $out;
    }

    public static function commitments(array $q): array
    {
        $currency = self::currency($q);
        return ['currency' => $currency, 'commitments' => self::commitmentList($currency)];
    }

    /** Human explanation of a collection error (raw text kept when unknown). */
    private static function explain(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (str_contains($raw, 'IndirectCostDisabled')) {
            return __('Cost visibility is disabled for account administrators (EA); the contract administrator must enable it.', 'azurecost');
        }
        if (preg_match('/HTTP 40[13]|AuthorizationFailed/', $raw)) {
            return __('No permission: grant Reader and Cost Management Reader to the application on this subscription.', 'azurecost');
        }
        if (str_contains($raw, 'HTTP 429')) {
            return __('Cost API rate limit reached; it will be retried on the next collection.', 'azurecost');
        }
        if (preg_match('/Remote end closed|timed out|Connection/', $raw)) {
            return __('Connection interrupted; it will be retried on the next collection.', 'azurecost');
        }
        return mb_substr($raw, 0, 160);
    }

    /** One line per subscription: collection status, last day with cost and failure reason. */
    private static function coverageList(): array
    {
        $extras = [];
        $hidden = Entities::hidden();
        foreach (Db::select(Db::EXTRA_STATUS, [], Entities::criteria()) as $r) {
            $extras[$r['scope']][$r['kind']] = ['ok' => Collector::local($r['last_ok']), 'error' => self::explain($r['error'])];
        }
        $status = array_column(Db::select(Db::SCOPE_STATUS, [], Entities::criteria()), null, 'scope');
        $costs = array_column(Db::select(Db::COSTS, ['scope', Db::agg('MAX', 'day', 'last_day'), Db::agg('COUNT', 'id', 'n')], Entities::criteria(), ['GROUPBY' => ['scope']]), null, 'scope');
        $out = [];
        foreach (Db::select(Db::SUBSCRIPTIONS, ['subscription_id', 'name'], [], ['ORDER' => ['name']]) as $s) {
            $scope = '/subscriptions/' . $s['subscription_id'];
            if (in_array($scope, $hidden, true)) {
                continue;
            }
            $st = $status[$scope] ?? null;
            $has = (int) ($costs[$scope]['n'] ?? 0) > 0;
            if ($st && $st['error']) {
                $situation = $has ? 'warning' : 'error';
            } elseif ($st && $st['last_ok']) {
                $situation = $has ? 'ok' : 'empty';
            } else {
                $situation = $has ? 'ok' : 'waiting';
            }
            $out[] = [
                'subscription' => $s['name'], 'id' => $s['subscription_id'], 'status' => $situation,
                'last_day' => $costs[$scope]['last_day'] ?? null, 'rows' => (int) ($costs[$scope]['n'] ?? 0),
                'last_ok' => Collector::local($st['last_ok'] ?? null), 'reason' => self::explain($st['error'] ?? null),
                'extras' => $extras[$scope] ?? new \stdClass(),
            ];
        }
        return $out;
    }

    public static function coverage(array $q): array
    {
        $collections = Entities::restricted() ? [] : Db::select(
            Db::COLLECTIONS,
            ['id', 'date_start', 'date_end', 'mode', 'status', 'row_count', Db::expr("SUBSTRING(COALESCE(`error`, ''), 1, 300) AS `error`")],
            [],
            ['ORDER' => ['id DESC'], 'LIMIT' => Config::int('collections_shown')]
        );
        foreach ($collections as &$c) {
            $c['date_start'] = Collector::local($c['date_start']);
            $c['date_end'] = Collector::local($c['date_end']);
        }
        unset($c);
        return ['coverage' => self::coverageList(), 'collections' => $collections, 'alerts' => Entities::restricted() ? [] : Alert::active()];
    }

    /** Month boundaries of the requested period (resources and tags are stored per month). */
    private static function monthRange(array $q): array
    {
        [$from, $to] = self::period($q);
        return [substr($from, 0, 7) . '-01', substr($to, 0, 7) . '-01'];
    }

    public static function resources(array $q): array
    {
        [$m0, $m1] = self::monthRange($q);
        $currency = self::currency($q);
        $where = array_merge(['currency' => $currency], self::filter($q), Db::between('month', $m0, $m1));
        $search = mb_strtolower(self::str($q, 'search', 80));
        if ($search !== '') {
            $where[] = Db::like('resource', $search);
        }
        $total = Db::row(Db::RESOURCES, [Db::agg('SUM', 'amount', 'v'), Db::expr('COUNT(DISTINCT `resource`, `scope`) AS `n`')], $where);
        $limit = Config::int('top_resources');
        $items = [];
        $mandatory = self::mandatoryTags();
        $inventory = [];
        foreach ($mandatory ? Db::select(Db::INVENTORY, ['resource', 'tags'], Entities::criteria()) : [] as $i) {
            $inventory[$i['resource']] = (array) json_decode((string) $i['tags'], true);
        }
        $links = Link::map();
        $compliance = ['checked' => 0, 'checked_v' => 0.0, 'ok' => 0, 'ok_v' => 0.0, 'unknown' => 0, 'inventory' => count($inventory),
            'tags' => array_fill_keys($mandatory, ['n' => 0, 'v' => 0.0])];
        foreach (
            Db::select(
                Db::RESOURCES,
                ['resource', Db::agg('MAX', 'service', 'service'), Db::agg('MAX', 'resource_group', 'grp'), Db::agg('MAX', 'subscription', 'subscription'),
                Db::agg('MAX', 'provider', 'provider'), Db::agg('SUM', 'amount', 'v')],
                $where,
                ['GROUPBY' => ['resource', 'scope'], 'ORDER' => ['v DESC']]
            ) as $r
        ) {
            // every resource counts for the mandatory tags; only the first ones are listed
            $missing = self::missingTags($mandatory, $inventory[$r['resource']] ?? null);
            // Azure also bills things that are not resources (no ID starting with "/")
            $real = $r['provider'] !== 'azure' || str_starts_with($r['resource'], '/');
            if ($mandatory && $real) {
                if ($missing === null) {
                    $compliance['unknown']++;
                } else {
                    $compliance['checked']++;
                    $compliance['checked_v'] += (float) $r['v'];
                    if (!$missing) {
                        $compliance['ok']++;
                        $compliance['ok_v'] += (float) $r['v'];
                    }
                    foreach ($missing as $tag) {
                        $compliance['tags'][$tag]['n']++;
                        $compliance['tags'][$tag]['v'] += (float) $r['v'];
                    }
                }
            }
            if (count($items) >= $limit) {
                continue;
            }
            $type = $r['provider'] === 'azure' ? '-' : $r['service'];
            $parts = explode('/providers/', $r['resource'], 2);
            if (isset($parts[1])) {
                $p = explode('/', $parts[1]);
                $type = isset($p[1]) ? $p[0] . '/' . $p[1] : $p[0];
            }
            $name = Link::shortName($r['resource']);
            $items[] = ['name' => $name, 'id' => $r['resource'], 'type' => $type, 'service' => $r['service'],
                'group' => $r['grp'], 'subscription' => $r['subscription'], 'v' => self::f($r['v']),
                'missing' => $missing, 'asset' => $links[$r['resource']] ?? null, 'suggestion' => null, 'real' => $real];
        }
        $suggestions = Cost::canUpdate() ? Link::suggestions(array_column(array_filter($items, static fn ($i) => $i['asset'] === null), 'name')) : [];
        foreach ($items as &$item) {
            if ($item['asset'] === null && $item['real']) {
                $item['suggestion'] = $suggestions[mb_strtolower($item['name'])] ?? null;
            }
        }
        unset($item);
        foreach (['checked_v', 'ok_v'] as $k) {
            $compliance[$k] = self::f($compliance[$k]);
        }
        $compliance['tags'] = array_map(static fn ($tag) => ['key' => $tag, 'n' => $compliance['tags'][$tag]['n'], 'v' => self::f($compliance['tags'][$tag]['v'])], $mandatory);
        return [
            'currency' => $currency, 'month_from' => $m0, 'month_to' => $m1,
            'total' => self::f($total['v']), 'resources' => (int) $total['n'], 'limit' => $limit, 'items' => $items,
            'compliance' => $mandatory ? $compliance : null,
            'no_data' => !Db::exists(Db::RESOURCES, Entities::criteria()),
        ];
    }

    /** @return list<string> tag keys every resource should have */
    private static function mandatoryTags(): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string) Config::get('mandatory_tags'))))));
    }

    /**
     * Mandatory tags a resource lacks (an empty value counts as missing). Azure tag keys are not case sensitive.
     * Null when the resource is not in the inventory (deleted, or not collected yet).
     */
    private static function missingTags(array $mandatory, ?array $tags): ?array
    {
        if ($tags === null) {
            return null;
        }
        $have = [];
        foreach ($tags as $key => $value) {
            if (trim((string) $value) !== '') {
                $have[mb_strtolower(trim((string) $key))] = true;
            }
        }
        return array_values(array_filter($mandatory, static fn ($tag) => !isset($have[mb_strtolower($tag)])));
    }

    public static function tags(array $q): array
    {
        [$m0, $m1] = self::monthRange($q);
        $currency = self::currency($q);
        $filter = self::filter($q);
        $where = array_merge(['currency' => $currency], $filter, Db::between('month', $m0, $m1));
        $next = (new DateTimeImmutable($m1))->modify('+1 month')->format('Y-m-d');
        $total = (float) Db::value(
            Db::COSTS,
            Db::agg('SUM', 'amount', 'v'),
            array_merge(['currency' => $currency], $filter, [['day' => ['>=', $m0]], ['day' => ['<', $next]]])
        );
        $keys = array_map(
            static fn ($r) => ['key' => $r['tag_key'], 'v' => self::f($r['v']), 'pct' => $total ? round((float) $r['v'] / $total * 100, 1) : null],
            Db::select(Db::TAGS, ['tag_key', Db::agg('SUM', 'amount', 'v')], $where, ['GROUPBY' => ['tag_key'], 'ORDER' => ['v DESC']])
        );
        $values = [];
        $key = self::str($q, 'key');
        if ($key !== '') {
            $values = array_map(
                static fn ($r) => ['k' => $r['tag_value'], 'v' => self::f($r['v'])],
                Db::select(
                    Db::TAGS,
                    ['tag_value', Db::agg('SUM', 'amount', 'v')],
                    array_merge($where, ['tag_key' => Db::lit($key)]),
                    ['GROUPBY' => ['tag_value'], 'ORDER' => ['v DESC'], 'LIMIT' => Config::int('top_tag_values')]
                )
            );
        }
        return ['currency' => $currency, 'total' => round($total, 2), 'keys' => $keys, 'values' => $values];
    }

    /** Short translated summary of an Azure Advisor recommendation (original text kept otherwise). */
    private static function advisorSummary(?string $text): string
    {
        $map = [
            '/savings plan/i' => __('Consider a savings plan to get lower prices', 'azurecost'),
            '/Fabric reservations/i' => __('Consider Microsoft Fabric reservations to save over pay-as-you-go', 'azurecost'),
            '/virtual machine reserved instance/i' => __('Consider virtual machine reserved instances to save over on-demand prices', 'azurecost'),
            '/right-size|resize|underutilized/i' => __('Resize or shut down underutilized resources', 'azurecost'),
            '/unattached|unused|idle/i' => __('Remove unused resources (unattached disks or IP addresses)', 'azurecost'),
        ];
        foreach ($map as $pattern => $summary) {
            if ($text && preg_match($pattern, $text)) {
                return $summary;
            }
        }
        return (string) $text;
    }

    public static function savings(array $q): array
    {
        $currency = self::currency($q);
        $recs = [];
        // Advisor is Azure only
        $advisor = in_array(self::provider($q), ['', 'azure'], true)
            ? Db::select(
                Db::RECOMMENDATIONS,
                [],
                array_merge(['currency' => $currency], self::subFilter(self::str($q, 'subscription')), Entities::criteria()),
                ['ORDER' => ['annual_savings DESC']]
            ) : [];
        foreach ($advisor as $r) {
            $recs[] = [
                'subscription' => $r['subscription'], 'summary' => self::advisorSummary($r['problem']), 'original' => $r['problem'],
                'type' => $r['type'], 'sku' => $r['sku'], 'term' => $r['term'], 'quantity' => $r['quantity'],
                'impact' => $r['impact'], 'resource' => $r['resource'],
                'annual' => self::f($r['annual_savings']), 'monthly' => self::f($r['monthly_savings']),
            ];
        }
        $where = array_merge(['currency' => $currency], self::filter($q));
        $sum = Db::agg('SUM', 'amount', 'v');
        $amortized = array_column(Db::select(Db::AMORTIZED, [Db::month('month', 'm'), $sum], $where, ['GROUPBY' => ['m'], 'ORDER' => ['m']]), 'v', 'm');
        $actual = array_column(Db::select(Db::COSTS, [Db::month('day', 'm'), $sum], $where, ['GROUPBY' => ['m']]), 'v', 'm');
        $months = [];
        foreach (array_slice($amortized, -12, null, true) as $m => $v) {
            $a = (float) ($actual[$m] ?? 0);
            $months[] = ['k' => $m, 'actual' => round($a, 2), 'amortized' => self::f($v), 'delta' => round((float) $v - $a, 2)];
        }
        return [
            'currency' => $currency, 'recommendations' => $recs, 'count' => count($recs),
            'largest' => $recs ? max(array_column($recs, 'annual')) : 0.0, 'months' => $months,
        ];
    }

    private static function alerts(string $currency): array
    {
        $budgets = self::budgetList($currency);
        $statuses = array_column(self::commitmentList($currency), 'status');
        $adv = Db::row(Db::RECOMMENDATIONS, [Db::agg('MAX', 'annual_savings', 'm'), Db::agg('COUNT', 'id', 'n')], Entities::criteria());
        return [
            'commitment' => in_array('depleted', $statuses, true) ? 'depleted' : (in_array('risk', $statuses, true) ? 'risk' : null),
            'budget_over' => count(array_filter($budgets, static fn ($b) => $b['status'] === 'over')),
            'budget_risk' => count(array_filter($budgets, static fn ($b) => $b['status'] === 'risk')),
            'annual_savings' => self::f($adv['m'] ?? 0), 'recommendations' => (int) ($adv['n'] ?? 0),
            'collection_problems' => count(array_filter(self::coverageList(), static fn ($c) => in_array($c['status'], ['warning', 'error'], true))),
        ];
    }

    /** Rows of the CSV export (header first). */
    public static function export(array $q): array
    {
        [$from, $to] = self::period($q);
        $rows = [[
            __('Day', 'azurecost'), __('Subscription', 'azurecost'), __('Service', 'azurecost'),
            __('Resource group', 'azurecost'), __('Currency', 'azurecost'), __('Cost', 'azurecost'),
            __('Provider', 'azurecost'),
        ]];
        foreach (
            Db::select(
                Db::COSTS,
                ['day', 'subscription', 'service', 'resource_group', 'currency', 'amount', 'provider'],
                array_merge(self::filter($q), Db::between('day', $from, $to)),
                ['ORDER' => ['day', 'subscription', 'service']]
            ) as $r
        ) {
            $r['amount'] = rtrim(rtrim($r['amount'], '0'), '.');
            $r['provider'] = Focus::providerName($r['provider']);
            // names come from the cloud providers and imported files
            foreach (['subscription', 'service', 'resource_group', 'currency', 'provider'] as $k) {
                $r[$k] = self::csvText((string) $r[$k]);
            }
            $rows[] = array_values($r);
        }
        return $rows;
    }

    /** A text starting like a formula gets a quote, so that spreadsheets do not run it. */
    private static function csvText(string $value): string
    {
        return preg_match('/^([=+@\t\r]|-.)/', $value) ? "'" . $value : $value;
    }

    // ------------------------------------------------------------------ write side
    public static function saveBudget(string $subscription, ?float $amount): void
    {
        if ($subscription === '*') {
            Entities::requireFullAccess();
        } elseif (!Db::exists(Db::COSTS, array_merge(['subscription' => Db::lit($subscription)], Entities::criteria()))) {
            throw new InvalidArgumentException(__('Unknown subscription.', 'azurecost'));
        }
        // budgets are keyed by name: refuse when a same-named subscription is hidden from the caller
        $hidden = $subscription === '*' ? [] : Entities::hidden();
        if ($hidden && Db::exists(Db::COSTS, ['subscription' => Db::lit($subscription), 'scope' => $hidden])) {
            throw new InvalidArgumentException(__('Unknown subscription.', 'azurecost'));
        }
        if ($amount === null) {
            Db::delete(Db::BUDGETS, ['subscription' => Db::lit($subscription)]);
            return;
        }
        if (!($amount > 0 && $amount < 1e12)) {
            throw new InvalidArgumentException(__('Amount out of range.', 'azurecost'));
        }
        Db::upsert(Db::BUDGETS, ['amount' => $amount], ['subscription' => $subscription]);
    }

    /** Creates ($id = 0) or updates a commitment; returns its id. */
    public static function saveCommitment(int $id, string $name, float $amount, ?string $start, ?string $end): int
    {
        Entities::requireFullAccess();
        $name = mb_substr(trim($name), 0, 255);
        if ($name === '') {
            throw new InvalidArgumentException(__('The name is required.', 'azurecost'));
        }
        if (!($amount > 0 && $amount < 1e12)) {
            throw new InvalidArgumentException(__('Amount out of range.', 'azurecost'));
        }
        $start = $start ? self::date($start) : null;
        $end = $end ? self::date($end) : null;
        if ($start && $end && $end <= $start) {
            throw new InvalidArgumentException(__('The end date must be after the start date.', 'azurecost'));
        }
        $fields = ['name' => $name, 'amount' => $amount, 'date_start' => $start, 'date_end' => $end];
        if ($id > 0) {
            Db::update(Db::COMMITMENTS, $fields, ['id' => $id]);
            return $id;
        }
        return Db::insert(Db::COMMITMENTS, $fields);
    }

    /** Links a commitment to a GLPI contract ($contracts_id = 0 unlinks it). */
    /**
     * Links a commitment to a contract, or unlinks it ($contracts_id 0). $from_contract is the contract the caller
     * acts from when unlinking: a commitment already tied to another contract is left alone.
     */
    public static function linkCommitment(int $id, int $contracts_id, int $from_contract = 0): void
    {
        Entities::requireFullAccess();
        $current = Db::row(Db::COMMITMENTS, ['contracts_id'], ['id' => $id]);
        if ($current === null) {
            throw new InvalidArgumentException(__('Unknown commitment.', 'azurecost'));
        }
        $acting = $contracts_id > 0 ? $contracts_id : $from_contract;
        if ($acting > 0 && (int) $current['contracts_id'] > 0 && (int) $current['contracts_id'] !== $acting) {
            throw new InvalidArgumentException(__('Unknown commitment.', 'azurecost'));
        }
        if ($contracts_id > 0 && !Db::exists('glpi_contracts', ['id' => $contracts_id])) {
            throw new InvalidArgumentException(__('Unknown contract.', 'azurecost'));
        }
        Db::update(Db::COMMITMENTS, ['contracts_id' => max(0, $contracts_id)], ['id' => $id]);
    }

    public static function deleteCommitment(int $id): void
    {
        Entities::requireFullAccess();
        Db::delete(Db::COMMITMENTS, ['id' => $id]);
    }
}
