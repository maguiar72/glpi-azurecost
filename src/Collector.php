<?php

namespace GlpiPlugin\Azurecost;

use CronTask;
use DateTimeImmutable;
use DateTimeZone;
use GLPIKey;
use RuntimeException;
use Throwable;

/**
 * Collector: reads Azure Cost Management (and Azure Advisor) with an application registration
 * (client credentials) and fills the tables of the plugin.
 *
 * A collection is a queue of short steps (one month of daily cost of one subscription, one window
 * of per-resource cost, the tags of a subscription...). Each execution of the automatic action
 * works for a limited time and stops; the next execution resumes where it stopped. This keeps
 * the GLPI scheduler free even when the cost API is slow or throttled (HTTP 429).
 *
 * Collections start on the scheduled days and hours (settings "collect_days" and "collect_hours",
 * in the schedule time zone) or when requested; they can be paused and canceled.
 * The first collection, or a requested full one, goes back "backfill_months"; the daily ones
 * re-read the last "refresh_days" days, because Azure keeps adjusting recent days.
 */
final class Collector
{
    private const API_COST = '2023-11-01';
    private const ARM = 'https://management.azure.com';
    public const ENV_SECRET = 'AZURECOST_CLIENT_SECRET';

    /** @var callable(string,string,array<string,string>,?string):array{status:int,headers:array<string,string>,body:string} */
    private $transport;
    /** @var callable(int):void */
    private $sleep;
    private ?string $token = null;
    private int $token_expires = 0;
    private float $deadline = 0.0;
    private array $cfg;
    private ?string $fallback_currency = null;
    private ?string $secret_override = null;

    public function __construct(?callable $transport = null, ?callable $sleep = null)
    {
        $this->transport = $transport ?? [Http::class, 'request'];
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->cfg = Config::all();
    }

    // ------------------------------------------------------------------ settings and state
    public static function secret(): string
    {
        $env = getenv(self::ENV_SECRET);
        if (is_string($env) && $env !== '') {
            return $env;
        }
        $stored = (string) (\Config::getConfigurationValues(Config::CONTEXT, ['client_secret'])['client_secret'] ?? '');
        return $stored === '' ? '' : (string) (new GLPIKey())->decrypt($stored);
    }

    public static function configured(): bool
    {
        $cfg = Config::all();
        return trim((string) $cfg['tenant']) !== '' && trim((string) $cfg['client_id']) !== '' && self::secret() !== '';
    }

    /** Queue of the collection in progress, or null. */
    public static function state(): ?array
    {
        $raw = (string) (\Config::getConfigurationValues(Config::CONTEXT, ['collector_state'])['collector_state'] ?? '');
        $state = $raw === '' ? null : json_decode($raw, true);
        return is_array($state) ? $state : null;
    }

    private static function saveState(?array $state): void
    {
        \Config::setConfigurationValues(Config::CONTEXT, ['collector_state' => $state === null ? '' : json_encode($state, JSON_UNESCAPED_SLASHES)]);
    }

    /** Asks for a collection on the next execution of the automatic action. */
    public static function request(bool $full): void
    {
        \Config::setConfigurationValues(Config::CONTEXT, ['collector_request' => $full ? 'full' : 'incremental']);
    }

    public static function requested(): bool
    {
        return self::pendingRequest() !== '';
    }

    private static function pendingRequest(): string
    {
        return (string) (\Config::getConfigurationValues(Config::CONTEXT, ['collector_request'])['collector_request'] ?? '');
    }

    private static function utc(string $when = 'now'): DateTimeImmutable
    {
        return new DateTimeImmutable($when, new DateTimeZone('UTC'));
    }

    /** Converts a stored UTC date-time ('Y-m-d H:i:s') to the display time zone (same format); null stays null. */
    public static function local(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return $utc;
        }
        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(self::timezone())->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return $utc;
        }
    }

    /** Time zone of the schedule: the plugin setting, else the GLPI one, else the PHP default. */
    public static function timezone(): DateTimeZone
    {
        global $CFG_GLPI;
        foreach ([(string) Config::get('timezone'), (string) ($CFG_GLPI['timezone'] ?? ''), date_default_timezone_get()] as $name) {
            if ($name !== '' && $name !== '0') {
                try {
                    return new DateTimeZone($name);
                } catch (Throwable) {
                    continue;
                }
            }
        }
        return new DateTimeZone('UTC');
    }

    public static function paused(): bool
    {
        return !Config::int('collect_enabled');
    }

    /** Scheduled days (1 = Monday ... 7 = Sunday) and hours (0-23), from the settings. */
    public static function schedule(): array
    {
        $list = static fn (string $csv, int $min, int $max): array => array_values(array_unique(array_filter(
            array_map('intval', array_filter(explode(',', $csv), static fn ($v) => trim($v) !== '')),
            static fn ($v) => $v >= $min && $v <= $max
        )));
        return ['days' => $list((string) Config::get('collect_days'), 1, 7), 'hours' => $list((string) Config::get('collect_hours'), 0, 23)];
    }

    /** The scheduled moment closest to $from, looking $direction (-1 = most recent past, 1 = next). */
    public static function slot(int $direction, ?DateTimeImmutable $from = null): ?DateTimeImmutable
    {
        $s = self::schedule();
        if (!$s['days'] || !$s['hours']) {
            return null;
        }
        $now = ($from ?? new DateTimeImmutable('now'))->setTimezone(self::timezone());
        $best = null;
        for ($d = 0; $d <= 8; $d++) {
            $day = $now->modify(($direction < 0 ? '-' : '+') . $d . ' days');
            if (!in_array((int) $day->format('N'), $s['days'], true)) {
                continue;
            }
            foreach ($s['hours'] as $hour) {
                $t = $day->setTime($hour, 0);
                if ($direction < 0 ? ($t <= $now && ($best === null || $t > $best)) : ($t > $now && ($best === null || $t < $best))) {
                    $best = $t;
                }
            }
            if ($best !== null) {
                break;
            }
        }
        return $best;
    }

    /** True when a scheduled moment has passed and no collection started since. */
    public static function due(): bool
    {
        $slot = self::paused() ? null : self::slot(-1);
        if ($slot === null) {
            return false;
        }
        $last = Db::value('SELECT MAX(`date_start`) FROM `' . Db::COLLECTIONS . "` WHERE `mode` = 'azure'");
        return !$last || $last < $slot->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Stops the collection in progress (what was already stored is kept) and drops any pending request. */
    public static function cancel(): bool
    {
        $state = self::state();
        \Config::setConfigurationValues(Config::CONTEXT, ['collector_request' => '']);
        if ($state === null) {
            return false;
        }
        Db::exec(
            'UPDATE `' . Db::COLLECTIONS . "` SET `date_end` = ?, `status` = 'canceled', `row_count` = ? WHERE `id` = ?",
            [self::utc()->format('Y-m-d H:i:s'), (int) $state['rows'], (int) $state['id']]
        );
        self::saveState(null);
        return true;
    }

    /** Summary for the settings screen and the panel header. */
    public static function status(): array
    {
        $tz = self::timezone();
        $next = self::paused() ? null : self::slot(1);
        return [
            'configured' => self::configured(), 'paused' => self::paused(), 'progress' => self::progress(), 'requested' => self::requested(),
            'timezone' => $tz->getName(), 'now' => (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i'),
            'next' => $next?->format('Y-m-d H:i'),
        ];
    }

    public static function progress(): ?array
    {
        $state = self::state();
        return $state ? ['done' => (int) $state['pos'], 'total' => count($state['steps']), 'full' => (bool) $state['full']] : null;
    }

    // ------------------------------------------------------------------ automatic action
    public static function cronInfo($name)
    {
        return ['description' => __('Collects Azure cost data (Azure Cost)', 'azurecost')];
    }

    public static function cronCollect(CronTask $task): int
    {
        if (!self::configured()) {
            return 0;
        }
        try {
            $result = (new self())->run(Config::int('time_budget'));
        } catch (Throwable $e) {
            $task->log('Azure Cost: ' . $e->getMessage());
            return 0;
        }
        if (in_array($result['status'], ['idle', 'paused'], true)) {
            return 0;
        }
        $task->addVolume($result['rows']);
        $task->log(sprintf('Azure Cost: %s, %d step(s), %d row(s)', $result['status'], $result['steps'], $result['rows']));
        return 1;
    }

    // ------------------------------------------------------------------ run
    /**
     * Works on the collection for up to $budget seconds (and at most $max_steps steps, when given).
     * @return array{status:string,steps:int,rows:int} status: paused | idle | running | ok | partial | error
     */
    public function run(int $budget, int $max_steps = 0, bool $even_if_paused = false): array
    {
        if (self::paused() && !$even_if_paused) {
            return ['status' => 'paused', 'steps' => 0, 'rows' => 0];
        }
        $this->deadline = microtime(true) + max(5, $budget);
        $state = self::state();
        if ($state === null) {
            $request = self::pendingRequest();
            if ($request === '' && !self::due()) {
                return ['status' => 'idle', 'steps' => 0, 'rows' => 0];
            }
            $state = $this->start($request === 'full');
            \Config::setConfigurationValues(Config::CONTEXT, ['collector_request' => '']);
            if ($state === null) {
                return ['status' => 'error', 'steps' => 0, 'rows' => 0];
            }
            self::saveState($state);
        }

        $steps = 0;
        $rows = 0;
        while ($state['pos'] < count($state['steps']) && microtime(true) < $this->deadline && ($max_steps === 0 || $steps < $max_steps)) {
            [$scope, $kind] = $state['steps'][$state['pos']];
            if (!in_array($scope, $state['failed'], true)) {
                try {
                    $n = $this->step($state, $state['steps'][$state['pos']]);
                    $rows += $n;
                    $state['rows'] += $kind === 'costs' ? $n : 0;
                } catch (DeferException) {
                    // throttled beyond the time left: the same step is retried on the next execution
                    $state['defers'] = (int) ($state['defers'] ?? 0) + 1;
                    if ($state['defers'] <= 5) {
                        break;
                    }
                    $this->fail($state, $scope, $kind, 'HTTP 429: still throttled after several executions');
                } catch (Throwable $e) {
                    $this->fail($state, $scope, $kind, $e->getMessage());
                }
            }
            $state['pos']++;
            $state['defers'] = 0;
            $steps++;
            self::saveState($state);
        }

        if ($state['pos'] < count($state['steps'])) {
            self::saveState($state);
            return ['status' => 'running', 'steps' => $steps, 'rows' => $rows];
        }
        $status = !$state['errors'] ? 'ok' : ($state['rows'] > 0 ? 'partial' : 'error');
        Db::exec(
            'UPDATE `' . Db::COLLECTIONS . '` SET `date_end` = ?, `status` = ?, `row_count` = ?, `error` = ? WHERE `id` = ?',
            [self::utc()->format('Y-m-d H:i:s'), $status, $state['rows'], $state['errors'] ? mb_substr(implode(' | ', $state['errors']), 0, 2000) : null, $state['id']]
        );
        self::saveState(null);
        try {
            Alert::evaluate();   // budgets, commitments and collection problems, with the fresh data
        } catch (Throwable $e) {
            trigger_error('Azure Cost alerts: ' . $e->getMessage(), E_USER_WARNING);
        }
        return ['status' => $status, 'steps' => $steps, 'rows' => $rows];
    }

    /** Opens a collection and builds its queue; null when it cannot even start (error recorded). */
    private function start(bool $full): ?array
    {
        global $DB;

        // demonstration data never mixes with real data: it is dropped before the first real collection
        if ((int) Db::value('SELECT COUNT(*) FROM `' . Db::COLLECTIONS . "` WHERE `mode` = 'demo'") > 0) {
            foreach (Db::COLLECTED as $table) {
                $DB->doQuery("DELETE FROM `{$table}`");
            }
        }
        $today = self::utc('today');
        $month = $today->modify('first day of this month');
        $full = $full || (int) Db::value('SELECT COUNT(*) FROM `' . Db::COSTS . "` WHERE `provider` = 'azure'") === 0;
        if ($full) {
            $from = $month->modify('-' . (max(1, (int) $this->cfg['backfill_months']) - 1) . ' months');
            $from_extra = max($from, $month->modify('-12 months'));
            $from_amortized = $from;
        } else {
            $from = $today->modify('-' . max(1, (int) $this->cfg['refresh_days']) . ' days');
            $from_extra = $month->modify('-2 months');
            $from_amortized = $from_extra;
        }
        $DB->insert(Db::COLLECTIONS, ['date_start' => self::utc()->format('Y-m-d H:i:s'), 'mode' => 'azure', 'status' => 'running']);
        $id = (int) $DB->insertId();

        try {
            $scopes = $this->scopes();
            if (!$scopes) {
                throw new RuntimeException('no subscription visible to the application: grant Reader and Cost Management Reader on the subscriptions (or Billing Reader)');
            }
        } catch (Throwable $e) {
            Db::exec(
                'UPDATE `' . Db::COLLECTIONS . "` SET `date_end` = ?, `status` = 'error', `row_count` = 0, `error` = ? WHERE `id` = ?",
                [self::utc()->format('Y-m-d H:i:s'), mb_substr($e->getMessage(), 0, 2000), $id]
            );
            return null;
        }

        $fmt = static fn (DateTimeImmutable $d): string => $d->format('Y-m-d');
        $steps = [];
        foreach ($scopes as $scope) {
            foreach (self::months($from, $today) as [$a, $b]) {
                $steps[] = [$scope, 'costs', $fmt($a), $fmt($b)];
            }
            if (!str_starts_with($scope, '/subscriptions/')) {
                continue;   // per-resource, tag and Advisor data exist per subscription only
            }
            foreach (self::windows($from_extra, $today) as [$a, $b]) {
                $steps[] = [$scope, 'resources', $fmt($a), $fmt($b)];
            }
            foreach (self::windows($from_amortized, $today) as [$a, $b]) {
                $steps[] = [$scope, 'amortized', $fmt($a), $fmt($b)];
            }
            $steps[] = [$scope, 'tags', $fmt($from_extra), $fmt($today)];
            $steps[] = [$scope, 'advisor', '', ''];
            $steps[] = [$scope, 'inventory', '', ''];
        }
        return ['id' => $id, 'full' => $full, 'steps' => $steps, 'pos' => 0, 'rows' => 0,
            'errors' => [], 'failed' => [], 'kind_errors' => [], 'scope_rows' => []];
    }

    /** Calendar months between two dates, clipped to them. */
    private static function months(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $out = [];
        for ($d = $from->modify('first day of this month'); $d <= $to; $d = $d->modify('+1 month')) {
            $out[] = [max($d, $from), min($d->modify('last day of this month'), $to)];
        }
        return $out;
    }

    /** Windows of at most 11 months (the cost API refuses periods longer than one year). */
    private static function windows(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $out = [];
        for ($a = $from; $a <= $to; $a = $b->modify('+1 day')) {
            $b = min($to, $a->modify('first day of this month')->modify('+11 months')->modify('-1 day'));
            $out[] = [$a, $b];
        }
        return $out;
    }

    private function fail(array &$state, string $scope, string $kind, string $message): void
    {
        $message = mb_substr($message, 0, 400);
        $state['errors'][] = "{$scope} ({$kind}): {$message}";
        $now = self::utc()->format('Y-m-d H:i:s');
        if ($kind === 'costs') {
            $state['failed'][] = $scope;   // without the daily cost the rest of the subscription is skipped
            Db::exec(
                'INSERT INTO `' . Db::SCOPE_STATUS . '` (`scope`, `last_error`, `error`) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE `last_error` = VALUES(`last_error`), `error` = VALUES(`error`)',
                [$scope, $now, $message]
            );
            return;
        }
        $state['kind_errors'][] = "{$scope}|{$kind}";
        Db::exec(
            'INSERT INTO `' . Db::EXTRA_STATUS . '` (`scope`, `kind`, `error`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `error` = VALUES(`error`)',
            [$scope, $kind, $message]
        );
    }

    /** Marks a kind as collected when its last step of the scope ends without any error. */
    private function succeed(array $state, string $scope, string $kind): void
    {
        $more = false;
        foreach (array_slice($state['steps'], $state['pos'] + 1) as $next) {
            $more = $more || ($next[0] === $scope && $next[1] === $kind);
        }
        if ($more || in_array("{$scope}|{$kind}", $state['kind_errors'], true)) {
            return;
        }
        $now = self::utc()->format('Y-m-d H:i:s');
        if ($kind === 'costs') {
            Db::exec(
                'INSERT INTO `' . Db::SCOPE_STATUS . '` (`scope`, `last_ok`, `row_count`) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE `last_ok` = VALUES(`last_ok`), `row_count` = VALUES(`row_count`), `error` = NULL',
                [$scope, $now, (int) ($state['scope_rows'][$scope] ?? 0)]
            );
            return;
        }
        Db::exec(
            'INSERT INTO `' . Db::EXTRA_STATUS . '` (`scope`, `kind`, `last_ok`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `last_ok` = VALUES(`last_ok`), `error` = NULL',
            [$scope, $kind, $now]
        );
    }

    /** Executes one step; returns the number of rows written. */
    private function step(array &$state, array $step): int
    {
        [$scope, $kind, $from, $to] = $step;
        $n = match ($kind) {
            'costs' => $this->stepCosts($scope, $from, $to),
            'resources' => $this->stepResources($scope, $from, $to),
            'amortized' => $this->stepAmortized($scope, $from, $to),
            'tags' => $this->stepTags($scope, $from, $to),
            'advisor' => $this->stepAdvisor($scope),
            'inventory' => $this->stepInventory($scope),
            default => throw new RuntimeException("unknown step {$kind}"),
        };
        if ($kind === 'costs') {
            $state['scope_rows'][$scope] = ($state['scope_rows'][$scope] ?? 0) + $n;
        }
        $this->succeed($state, $scope, $kind);
        return $n;
    }

    private function subscriptionName(string $scope): string
    {
        $id = substr($scope, (int) strrpos($scope, '/') + 1);
        return (string) (Db::value('SELECT `name` FROM `' . Db::SUBSCRIPTIONS . '` WHERE `subscription_id` = ?', [$id]) ?: $id);
    }

    private static function uid(string ...$parts): string
    {
        return sha1(implode('|', $parts));
    }

    private function stepCosts(string $scope, string $from, string $to): int
    {
        $by_subscription = str_starts_with($scope, '/subscriptions/');
        $dimension = $by_subscription ? 'ResourceGroupName' : 'SubscriptionName';
        $name = $by_subscription ? $this->subscriptionName($scope) : '';
        $rows = [];
        foreach ($this->query($scope, 'ActualCost', 'Daily', $from, $to, ['ServiceName', $dimension]) as $r) {
            $d = (string) (int) $r['UsageDate'];
            $day = substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2);
            $subscription = $by_subscription ? $name : ((string) ($r[$dimension] ?? '') ?: '(no subscription)');
            $group = $by_subscription ? (mb_strtolower((string) ($r[$dimension] ?? '')) ?: '(no group)') : '-';
            $service = (string) ($r['ServiceName'] ?? '') ?: '(no service)';
            $currency = (string) ($r['Currency'] ?? '') ?: $this->fallbackCurrency();
            $uid = self::uid($day, $scope, $subscription, $service, $group, $currency);
            $rows[$uid] ??= [$uid, $day, $scope, $subscription, $service, $group, $currency, 0.0];
            $rows[$uid][7] += (float) ($r['Cost'] ?? 0);
        }
        return Db::atomic(static function () use ($scope, $from, $to, $rows): int {
            Db::exec('DELETE FROM `' . Db::COSTS . '` WHERE `scope` = ? AND `day` BETWEEN ? AND ?', [$scope, $from, $to]);
            return Db::insertMany(Db::COSTS, ['uid', 'day', 'scope', 'subscription', 'service', 'resource_group', 'currency', 'amount'], array_values($rows));
        });
    }

    private static function resourceGroupOf(string $resource): string
    {
        $parts = explode('/', $resource);
        $i = array_search('resourcegroups', $parts, true);
        return ($i !== false && isset($parts[$i + 1])) ? $parts[$i + 1] : '-';
    }

    private function stepResources(string $scope, string $from, string $to): int
    {
        $name = $this->subscriptionName($scope);
        $rows = [];
        foreach ($this->query($scope, 'ActualCost', 'Monthly', $from, $to, ['ResourceId', 'ServiceName']) as $r) {
            $resource = mb_strtolower((string) ($r['ResourceId'] ?? '')) ?: '(no resource)';
            $uid = self::uid($r['month'], $scope, $resource, $r['Currency']);
            $rows[$uid] ??= [$uid, $r['month'], $scope, $name, $resource, (string) ($r['ServiceName'] ?? '') ?: '(no service)',
                self::resourceGroupOf($resource), $r['Currency'], 0.0];
            $rows[$uid][8] += $r['Cost'];
        }
        return $this->replaceMonths(Db::RESOURCES, $scope, $from, $to, ['uid', 'month', 'scope', 'subscription', 'resource', 'service', 'resource_group', 'currency', 'amount'], $rows);
    }

    private function stepAmortized(string $scope, string $from, string $to): int
    {
        $name = $this->subscriptionName($scope);
        $rows = [];
        foreach ($this->query($scope, 'AmortizedCost', 'Monthly', $from, $to, ['ServiceName']) as $r) {
            $service = (string) ($r['ServiceName'] ?? '') ?: '(no service)';
            $uid = self::uid($r['month'], $scope, $service, $r['Currency']);
            $rows[$uid] ??= [$uid, $r['month'], $scope, $name, $service, $r['Currency'], 0.0];
            $rows[$uid][6] += $r['Cost'];
        }
        return $this->replaceMonths(Db::AMORTIZED, $scope, $from, $to, ['uid', 'month', 'scope', 'subscription', 'service', 'currency', 'amount'], $rows);
    }

    private function stepTags(string $scope, string $from, string $to): int
    {
        $name = $this->subscriptionName($scope);
        $keys = array_column($this->arm(self::ARM . $scope . '/tagNames?api-version=2021-04-01')['value'] ?? [], 'tagName');
        $wanted = array_filter(array_map('trim', explode(',', (string) $this->cfg['tags'])));
        if ($wanted) {
            $keys = array_values(array_intersect($keys, $wanted));
        }
        $rows = [];
        $a = new DateTimeImmutable($from);
        $b = new DateTimeImmutable($to);
        foreach (array_slice($keys, 0, max(1, (int) $this->cfg['max_tag_keys'])) as $key) {
            foreach (self::windows($a, $b) as [$w0, $w1]) {
                foreach ($this->query($scope, 'ActualCost', 'Monthly', $w0->format('Y-m-d'), $w1->format('Y-m-d'), [['type' => 'TagKey', 'name' => $key]]) as $r) {
                    $value = (string) ($r['TagValue'] ?? '') ?: '(empty)';
                    $uid = self::uid($r['month'], $scope, $key, $value, $r['Currency']);
                    $rows[$uid] ??= [$uid, $r['month'], $scope, $name, $key, $value, $r['Currency'], 0.0];
                    $rows[$uid][7] += $r['Cost'];
                }
            }
        }
        return $this->replaceMonths(Db::TAGS, $scope, $from, $to, ['uid', 'month', 'scope', 'subscription', 'tag_key', 'tag_value', 'currency', 'amount'], $rows);
    }

    private function replaceMonths(string $table, string $scope, string $from, string $to, array $columns, array $rows): int
    {
        $m0 = substr($from, 0, 7) . '-01';
        $m1 = substr($to, 0, 7) . '-01';
        return Db::atomic(static function () use ($table, $scope, $m0, $m1, $columns, $rows): int {
            Db::exec("DELETE FROM `{$table}` WHERE `scope` = ? AND `month` BETWEEN ? AND ?", [$scope, $m0, $m1]);
            return Db::insertMany($table, $columns, array_values($rows));
        });
    }

    private function stepAdvisor(string $scope): int
    {
        $name = $this->subscriptionName($scope);
        $rows = [];
        $url = self::ARM . $scope . "/providers/Microsoft.Advisor/recommendations?api-version=2023-01-01&\$filter=Category%20eq%20%27Cost%27";
        while ($url) {
            $page = $this->arm($url);
            foreach ($page['value'] ?? [] as $r) {
                $p = $r['properties'] ?? [];
                $x = $p['extendedProperties'] ?? [];
                $uid = self::uid((string) $r['name'], $scope);
                $rows[$uid] = [
                    $uid, mb_substr((string) $r['name'], 0, 255), $scope, $name,
                    $x['reservedResourceType'] ?? $x['recommendationSubCategory'] ?? $p['impactedField'] ?? null,
                    $x['sku'] ?? null, $p['impact'] ?? null, $p['shortDescription']['problem'] ?? null, $p['impactedValue'] ?? null,
                    $x['term'] ?? null, isset($x['qty']) ? (string) $x['qty'] : null,
                    (float) ($x['annualSavingsAmount'] ?? 0), (float) ($x['savingsAmount'] ?? 0), (string) ($x['savingsCurrency'] ?? '') ?: $this->fallbackCurrency(),
                ];
            }
            $url = $page['nextLink'] ?? null;
        }
        return Db::atomic(static function () use ($scope, $rows): int {
            Db::exec('DELETE FROM `' . Db::RECOMMENDATIONS . '` WHERE `scope` = ?', [$scope]);
            return Db::insertMany(Db::RECOMMENDATIONS, ['uid', 'recommendation', 'scope', 'subscription', 'type', 'sku', 'impact', 'problem',
                'resource', 'term', 'quantity', 'annual_savings', 'monthly_savings', 'currency'], array_values($rows));
        });
    }

    /** Resources that exist now, with their tags (not inherited from the resource group). Reader role is enough. */
    private function stepInventory(string $scope): int
    {
        $name = $this->subscriptionName($scope);
        $rows = [];
        $url = self::ARM . $scope . '/resources?api-version=2021-04-01';
        while ($url) {
            $page = $this->arm($url);
            foreach ($page['value'] ?? [] as $r) {
                $id = mb_strtolower((string) ($r['id'] ?? ''));
                if ($id !== '') {
                    $uid = self::uid($scope, $id);
                    $rows[$uid] = [$uid, $scope, $name, $id, json_encode((object) ($r['tags'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
                }
            }
            $url = $page['nextLink'] ?? null;
        }
        return Db::atomic(static function () use ($scope, $rows): int {
            Db::exec('DELETE FROM `' . Db::INVENTORY . '` WHERE `scope` = ?', [$scope]);
            return Db::insertMany(Db::INVENTORY, ['uid', 'scope', 'subscription', 'resource', 'tags'], array_values($rows));
        });
    }

    // ------------------------------------------------------------------ Azure
    /** Scopes to collect: the configured ones, or every enabled subscription the application can see. */
    private function scopes(): array
    {
        $fixed = array_values(array_filter(array_map('trim', explode(',', (string) $this->cfg['scopes']))));
        $subs = $this->subscriptions();
        if ($fixed) {
            return $fixed;
        }
        $enabled = array_filter($subs, static fn ($s) => in_array($s['state'] ?? '', ['Enabled', 'Warned', 'PastDue'], true));
        return array_values(array_map(static fn ($s) => '/subscriptions/' . $s['subscriptionId'], $enabled));
    }

    /** Subscriptions visible to the application (also remembered, to offer them in the settings). */
    private function subscriptions(): array
    {
        $subs = [];
        $url = self::ARM . '/subscriptions?api-version=2022-12-01';
        while ($url) {
            $page = $this->arm($url);
            $subs = array_merge($subs, $page['value'] ?? []);
            $url = $page['nextLink'] ?? null;
        }
        foreach ($subs as $s) {
            Db::exec(
                'INSERT INTO `' . Db::SUBSCRIPTIONS . '` (`subscription_id`, `name`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `name` = VALUES(`name`)',
                [$s['subscriptionId'], $s['displayName']]
            );
        }
        return $subs;
    }

    /**
     * Connection test: authenticates, lists the subscriptions and checks, on each enabled one, whether
     * the application can read costs. Values not given fall back to the stored settings, so the form
     * can be tested before it is saved. Nothing is collected.
     * @return array{ok:bool,stage:string,message:string,subscriptions:list<array<string,mixed>>}
     */
    public function probe(?string $tenant = null, ?string $client_id = null, ?string $secret = null, int $max_checks = 20): array
    {
        if ($tenant !== null && trim($tenant) !== '') {
            $this->cfg['tenant'] = trim($tenant);
        }
        if ($client_id !== null && trim($client_id) !== '') {
            $this->cfg['client_id'] = trim($client_id);
        }
        if ($secret !== null && $secret !== '') {
            $this->secret_override = $secret;
        }
        $this->deadline = microtime(true) + 45;
        $out = ['ok' => false, 'stage' => 'settings', 'message' => '', 'subscriptions' => []];
        if (trim((string) $this->cfg['tenant']) === '' || trim((string) $this->cfg['client_id']) === '' || ($this->secret_override ?? self::secret()) === '') {
            $out['message'] = __('Fill in the tenant, the application (client) ID and the client secret.', 'azurecost');
            return $out;
        }
        try {
            $out['stage'] = 'authentication';
            $this->accessToken();
            $out['stage'] = 'subscriptions';
            $subs = $this->subscriptions();
        } catch (DeferException) {
            $out['message'] = __('Azure asked to wait (too many requests). Try again in a few minutes.', 'azurecost');
            return $out;
        } catch (Throwable $e) {
            $out['message'] = mb_substr($e->getMessage(), 0, 300);
            return $out;
        }
        $checked = 0;
        foreach ($subs as $s) {
            $row = ['id' => (string) $s['subscriptionId'], 'name' => (string) $s['displayName'], 'state' => (string) ($s['state'] ?? ''), 'costs' => 'skipped', 'detail' => ''];
            if (in_array($row['state'], ['Enabled', 'Warned', 'PastDue'], true) && $checked < $max_checks && microtime(true) < $this->deadline) {
                $checked++;
                try {
                    $r = ($this->transport)(
                        'POST',
                        self::ARM . '/subscriptions/' . $row['id'] . '/providers/Microsoft.CostManagement/query?api-version=' . self::API_COST,
                        ['Authorization' => 'Bearer ' . $this->accessToken(), 'Content-Type' => 'application/json'],
                        json_encode(['type' => 'ActualCost', 'timeframe' => 'MonthToDate',
                            'dataset' => ['granularity' => 'None', 'aggregation' => ['totalCost' => ['name' => 'Cost', 'function' => 'Sum']]]])
                    );
                    if ($r['status'] >= 200 && $r['status'] < 300) {
                        $row['costs'] = 'ok';
                    } elseif ($r['status'] === 429) {
                        $row['costs'] = 'unknown';
                        $row['detail'] = 'HTTP 429';
                    } else {
                        $row['costs'] = 'denied';
                        $code = json_decode($r['body'], true)['error']['code'] ?? '';
                        $row['detail'] = 'HTTP ' . $r['status'] . ($code !== '' ? ': ' . mb_substr((string) $code, 0, 80) : '');
                    }
                } catch (Throwable $e) {
                    $row['costs'] = 'unknown';
                    $row['detail'] = mb_substr($e->getMessage(), 0, 120);
                }
            }
            $out['subscriptions'][] = $row;
        }
        $out['ok'] = true;
        $out['stage'] = 'done';
        $out['message'] = sprintf(__('Connected. %d subscription(s) visible to the application.', 'azurecost'), count($subs));
        return $out;
    }

    /** Cost Management query, all pages; rows as associative arrays (monthly rows get "month"). */
    private function query(string $scope, string $type, string $granularity, string $from, string $to, array $grouping): array
    {
        $body = [
            'type' => $type, 'timeframe' => 'Custom',
            'timePeriod' => ['from' => $from . 'T00:00:00Z', 'to' => $to . 'T23:59:59Z'],
            'dataset' => [
                'granularity' => $granularity,
                'aggregation' => ['totalCost' => ['name' => 'Cost', 'function' => 'Sum']],
                'grouping' => array_map(static fn ($g) => is_array($g) ? $g : ['type' => 'Dimension', 'name' => $g], $grouping),
            ],
        ];
        $url = self::ARM . $scope . '/providers/Microsoft.CostManagement/query?api-version=' . self::API_COST;
        $out = [];
        while ($url) {
            $p = $this->arm($url, $body)['properties'] ?? [];
            $columns = array_column($p['columns'] ?? [], 'name');
            foreach ($p['rows'] ?? [] as $row) {
                $r = array_combine($columns, $row);
                if ($granularity === 'Monthly') {
                    $r['month'] = substr((string) $r['BillingMonth'], 0, 10);
                    $r['Cost'] = (float) ($r['Cost'] ?? 0);
                    $r['Currency'] = (string) ($r['Currency'] ?? '') ?: $this->fallbackCurrency();
                }
                $out[] = $r;
            }
            $url = $p['nextLink'] ?? null;
            $this->pause((int) $this->cfg['request_pause']);
        }
        return $out;
    }

    /**
     * Currency assumed when Azure omits it (Advisor does for some recommendations): the configured
     * one, or the currency of the costs already collected.
     */
    private function fallbackCurrency(): string
    {
        return $this->fallback_currency ??= Query::currency();
    }

    private function pause(int $seconds): void
    {
        if ($seconds > 0) {
            ($this->sleep)($seconds);
        }
    }

    private function accessToken(): string
    {
        if ($this->token !== null && time() < $this->token_expires - 120) {
            return $this->token;
        }
        $body = http_build_query([
            'grant_type' => 'client_credentials', 'client_id' => trim((string) $this->cfg['client_id']),
            'client_secret' => $this->secret_override ?? self::secret(), 'scope' => self::ARM . '/.default',
        ]);
        $url = 'https://login.microsoftonline.com/' . rawurlencode(trim((string) $this->cfg['tenant'])) . '/oauth2/v2.0/token';
        $r = ($this->transport)('POST', $url, ['Content-Type' => 'application/x-www-form-urlencoded'], $body);
        $j = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($j) || empty($j['access_token'])) {
            // the response may describe the application: only the error code is kept, never the request
            throw new RuntimeException('authentication failed (HTTP ' . $r['status'] . '): ' . mb_substr((string) ($j['error'] ?? 'no token'), 0, 80));
        }
        $this->token = (string) $j['access_token'];
        $this->token_expires = time() + (int) ($j['expires_in'] ?? 3600);
        return $this->token;
    }

    /** GET/POST on Azure Resource Manager with retries on 429/5xx (honours Retry-After). */
    private function arm(string $url, ?array $body = null): array
    {
        // "nextLink" comes from the answer: the token only goes to Azure (some APIs write the port in it)
        if (!preg_match('~^' . preg_quote(self::ARM, '~') . '(:443)?/~i', $url)) {
            throw new RuntimeException('address outside Azure Resource Manager refused');
        }
        $attempts = 6;
        for ($n = 0; $n < $attempts; $n++) {
            try {
                $r = ($this->transport)(
                    $body === null ? 'GET' : 'POST',
                    $url,
                    ['Authorization' => 'Bearer ' . $this->accessToken(), 'Content-Type' => 'application/json'],
                    $body === null ? null : json_encode($body)
                );
            } catch (RuntimeException $e) {
                if (str_starts_with($e->getMessage(), 'authentication failed')) {
                    throw $e;
                }
                $r = ['status' => 599, 'headers' => [], 'body' => $e->getMessage()];   // network error: retried like a 5xx
            }
            if ($r['status'] >= 200 && $r['status'] < 300) {
                $j = json_decode($r['body'], true);
                if (!is_array($j)) {
                    throw new RuntimeException('invalid JSON from Azure');
                }
                return $j;
            }
            if (in_array($r['status'], [429, 500, 502, 503, 504, 599], true) && $n < $attempts - 1) {
                $h = array_change_key_case($r['headers']);
                $wait = (int) ($h['retry-after'] ?? $h['x-ms-ratelimit-microsoft.costmanagement-entity-retry-after'] ?? 0) ?: 10 * ($n + 1);
                $wait = min($wait, 120);
                if (microtime(true) + $wait > $this->deadline) {
                    throw new DeferException();
                }
                $this->pause($wait);
                continue;
            }
            throw new RuntimeException('HTTP ' . $r['status'] . ': ' . mb_substr($r['body'], 0, 300));
        }
        throw new RuntimeException('retries exhausted');
    }
}
