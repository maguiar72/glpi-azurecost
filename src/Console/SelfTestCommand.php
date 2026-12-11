<?php

namespace GlpiPlugin\Azurecost\Console;

use GlpiPlugin\Azurecost\AssetTab;
use GlpiPlugin\Azurecost\Link;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Console\AbstractCommand;
use GlpiPlugin\Azurecost\Config;
use GlpiPlugin\Azurecost\Alert;
use GlpiPlugin\Azurecost\Collector;
use GlpiPlugin\Azurecost\Cost;
use GlpiPlugin\Azurecost\Db;
use GlpiPlugin\Azurecost\Demo;
use GlpiPlugin\Azurecost\Entities;
use GlpiPlugin\Azurecost\Focus;
use GlpiPlugin\Azurecost\Importer;
use GlpiPlugin\Azurecost\Version;
use GlpiPlugin\Azurecost\Panel;
use GlpiPlugin\Azurecost\Query;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * php bin/console plugins:azurecost:selftest
 * Checks the installation and exercises every query and screen with demonstration data inside
 * a transaction that is rolled back: nothing is persisted and existing data is not touched.
 */
class SelfTestCommand extends AbstractCommand
{
    private int $failures = 0;
    private OutputInterface $out;

    protected function configure()
    {
        parent::configure();
        $this->setName('plugins:azurecost:selftest')
            ->setDescription('Self-test of the Azure Cost plugin (no network, nothing persisted)');
    }

    private function check(string $label, callable $test): void
    {
        try {
            $result = $test();
            $ok = $result === true || $result === null;
            $detail = is_string($result) ? $result : '';
        } catch (Throwable $e) {
            $ok = false;
            $detail = get_class($e) . ': ' . $e->getMessage();
        }
        $this->failures += $ok ? 0 : 1;
        $this->out->writeln(($ok ? '<info>ok</info>   ' : '<error>FAIL</error> ') . $label . ($ok || $detail === '' ? '' : " — {$detail}"));
    }

    /**
     * Simulated Azure: token, subscriptions, cost queries (with one throttled answer and one
     * paginated answer), tag names and Advisor. No network is used.
     */
    private function fakeAzure(array &$log): callable
    {
        $throttled = false;
        $paged = false;
        return static function (string $method, string $url, array $headers, ?string $body) use (&$log, &$throttled, &$paged): array {
            $json = static fn (array $data, int $status = 200, array $h = []) => ['status' => $status, 'headers' => $h, 'body' => json_encode($data)];
            $log[] = $method . ' ' . preg_replace('/\?.*$/', '', $url);
            if (str_contains($url, 'login.microsoftonline.com')) {
                return str_contains((string) $body, 'client_secret=') ? $json(['access_token' => 'fake', 'expires_in' => 3600]) : $json(['error' => 'invalid_client'], 401);
            }
            if (($headers['Authorization'] ?? '') !== 'Bearer fake') {
                return $json(['error' => 'no token'], 401);
            }
            if (str_contains($url, '/subscriptions?')) {
                return $json(['value' => [
                    ['subscriptionId' => 'aaaa', 'displayName' => 'Fake A', 'state' => 'Enabled'],
                    ['subscriptionId' => 'bbbb', 'displayName' => 'Fake B', 'state' => 'Enabled'],
                    ['subscriptionId' => 'cccc', 'displayName' => 'Fake disabled', 'state' => 'Disabled'],
                ]]);
            }
            if (str_contains($url, '/resources?')) {
                return $json(['value' => [['id' => '/subscriptions/x/resourceGroups/RG-One/providers/Microsoft.Compute/virtualMachines/VM-01', 'tags' => ['System' => 'erp']]]]);
            }
            if (str_contains($url, '/tagNames')) {
                return $json(['value' => [['tagName' => 'system'], ['tagName' => 'ignored']]]);
            }
            if (str_contains($url, 'Microsoft.Advisor')) {
                return $json(['value' => [['name' => 'rec-1', 'properties' => ['impact' => 'High', 'impactedField' => 'vm', 'impactedValue' => 'vm-01',
                    'shortDescription' => ['problem' => 'Right-size underutilized virtual machines'],
                    'extendedProperties' => ['annualSavingsAmount' => '120.5', 'savingsAmount' => '10.04', 'savingsCurrency' => 'USD']]]]]);
            }
            if (str_contains($url, 'Microsoft.CostManagement/query')) {
                if (!$throttled) {
                    $throttled = true;
                    return $json(['error' => 'too many requests'], 429, ['Retry-After' => '1']);
                }
                if (str_contains($url, 'page=2')) {
                    return $json(['properties' => ['columns' => [['name' => 'Cost'], ['name' => 'UsageDate'], ['name' => 'ServiceName'], ['name' => 'ResourceGroupName'], ['name' => 'Currency']],
                        'rows' => [[1.0, 20200101, 'Paged', 'RG-Paged', 'USD']]]]);
                }
                $q = json_decode((string) $body, true);
                if (!isset($q['timePeriod'])) {
                    return $json(['properties' => ['columns' => [['name' => 'Cost']], 'rows' => [[1.0]]]]);   // connection test
                }
                $from = new \DateTimeImmutable(substr($q['timePeriod']['from'], 0, 10));
                $to = new \DateTimeImmutable(substr($q['timePeriod']['to'], 0, 10));
                $group = $q['dataset']['grouping'];
                if ($q['dataset']['granularity'] === 'Daily') {
                    $rows = [];
                    for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
                        $rows[] = [10.0, (int) $d->format('Ymd'), 'Virtual Machines', 'RG-One', 'USD'];
                        $rows[] = [2.5, (int) $d->format('Ymd'), 'Storage', 'rg-one', 'USD'];
                        $rows[] = [0.5, (int) $d->format('Ymd'), 'Storage', 'RG-ONE', 'USD'];   // same group in another case: must be added up
                    }
                    $props = ['columns' => [['name' => 'Cost'], ['name' => 'UsageDate'], ['name' => 'ServiceName'], ['name' => 'ResourceGroupName'], ['name' => 'Currency']], 'rows' => $rows];
                    if (!$paged) {
                        $paged = true;
                        $props['nextLink'] = $url . '&page=2';
                    }
                    return $json(['properties' => $props]);
                }
                $month = $to->format('Y-m-01') . 'T00:00:00';
                if ($group[0]['type'] === 'TagKey') {
                    return $json(['properties' => ['columns' => [['name' => 'Cost'], ['name' => 'BillingMonth'], ['name' => 'TagKey'], ['name' => 'TagValue'], ['name' => 'Currency']],
                        'rows' => [[7.0, $month, 'system', 'erp', 'USD'], [3.0, $month, 'system', '', 'USD']]]]);
                }
                if ($group[0]['name'] === 'ResourceId') {
                    return $json(['properties' => ['columns' => [['name' => 'Cost'], ['name' => 'BillingMonth'], ['name' => 'ResourceId'], ['name' => 'ServiceName'], ['name' => 'Currency']],
                        'rows' => [[9.0, $month, '/subscriptions/x/resourceGroups/RG-One/providers/Microsoft.Compute/virtualMachines/VM-01', 'Virtual Machines', 'USD']]]]);
                }
                return $json(['properties' => ['columns' => [['name' => 'Cost'], ['name' => 'BillingMonth'], ['name' => 'ServiceName'], ['name' => 'Currency']],
                    'rows' => [[8.0, $month, 'Virtual Machines', 'USD']]]]);
            }
            return $json(['error' => 'unexpected ' . $url], 404);
        };
    }

    /** Contract link and alerts, on the demonstration data loaded by the caller. */
    private function phase3Checks(): void
    {
        global $CFG_GLPI, $DB;

        $contract = new \Contract();
        $cid = (int) $contract->add(['name' => 'Self-test contract', 'num' => '001/2026', 'entities_id' => 0, 'begin_date' => date('Y-m-d', strtotime('-40 days')), 'duration' => 12]);
        $this->check('contract: suggestion from the contract', static function () use ($contract, $cid) {
            $DB = $GLOBALS['DB'];
            $DB->insert('glpi_contractcosts', ['contracts_id' => $cid, 'name' => 'x', 'cost' => 1500.5, 'entities_id' => 0]);
            $contract->getFromDB($cid);
            $s = \GlpiPlugin\Azurecost\ContractTab::suggestion($contract);
            return ($s['name'] === 'Self-test contract (001/2026)' && abs($s['amount'] - 1500.5) < 0.01 && $s['start'] && $s['end'] > $s['start']) ?: json_encode($s);
        });
        $commitment = Query::saveCommitment(0, 'Self-test linked', 1e9, date('Y-m-d', strtotime('-40 days')), date('Y-m-d', strtotime('+300 days')));
        $this->check('contract: link, tab content and unlink', static function () use ($contract, $cid, $commitment) {
            Query::linkCommitment($commitment, $cid);
            $c = array_values(array_filter(Query::commitments([])['commitments'], static fn ($x) => $x['id'] === $commitment))[0];
            $html = \GlpiPlugin\Azurecost\ContractTab::render($contract);
            Query::linkCommitment($commitment, 0);
            $after = \GlpiPlugin\Azurecost\ContractTab::render($contract);
            return ($c['contracts_id'] === $cid && str_contains($html, 'Self-test linked') && str_contains($html, 'azc-fill')
                && !str_contains($after, 'azc-fill')) ?: 'unexpected tab';
        });
        $this->check('contract: unknown contract refused', static function () use ($commitment) {
            try {
                Query::linkCommitment($commitment, 99999999);
            } catch (\InvalidArgumentException) {
                return true;
            }
            return 'accepted';
        });
        $this->check('contract: a commitment of another contract is neither re-linked nor unlinked', static function () use ($commitment, $cid) {
            Query::linkCommitment($commitment, $cid);
            $refused = 0;
            foreach ([static fn () => Query::linkCommitment($commitment, 0, $cid + 1000), static fn () => Query::linkCommitment($commitment, $cid + 1000)] as $try) {
                try {
                    $try();
                } catch (\InvalidArgumentException) {
                    $refused++;
                }
            }
            $kept = (int) Db::value(Db::COMMITMENTS, 'contracts_id', ['id' => $commitment]) === $cid;
            Query::linkCommitment($commitment, 0, $cid);
            return ($refused === 2 && $kept && (int) Db::value(Db::COMMITMENTS, 'contracts_id', ['id' => $commitment]) === 0) ?: 'unexpected link state';
        });
        Query::deleteCommitment($commitment);

        $this->check('alerts: notification and template are installed', static fn () => countElementsInTable('glpi_notifications', ['itemtype' => Alert::class, 'event' => 'alert']) === 1
            && countElementsInTable('glpi_notificationtemplates', ['itemtype' => Alert::class]) === 1
            && countElementsInTable('glpi_notificationtargets', ['notifications_id' => (int) Db::value('glpi_notifications', 'id', ['itemtype' => Alert::class])]) === 2
            ?: 'notification objects missing');
        Db::clear(Db::ALERTS);
        \Config::setConfigurationValues(Config::CONTEXT, ['alerts_enabled' => 1, 'alert_budget' => 1, 'alert_commitment' => 1, 'alert_collection' => 1, 'renotify_days' => 7]);
        // notifications switched on in memory only, to see the e-mails being queued
        $saved = [$CFG_GLPI['use_notifications'] ?? 0, $CFG_GLPI['notifications_mailing'] ?? 0, $CFG_GLPI['admin_email'] ?? ''];
        [$CFG_GLPI['use_notifications'], $CFG_GLPI['notifications_mailing'], $CFG_GLPI['admin_email']] = [1, 1, 'admin@example.org'];
        $queued = static fn (): int => countElementsInTable('glpi_queuednotifications', ['itemtype' => Alert::class]);
        $this->check('alerts: nothing to report on healthy data', static fn () => Alert::evaluate() === ['new' => 0, 'closed' => 0, 'repeated' => 0, 'active' => 0] ?: json_encode(Alert::current()));
        $this->check('alerts: budget exceeded and depleted commitment raise alerts and queue e-mails', static function () use ($queued) {
            $before = $queued();
            Query::saveBudget('*', 1.0);
            Query::saveCommitment(0, 'Self-test depleted', 100.0, date('Y-m-d', strtotime('-60 days')), null);
            $r = Alert::evaluate();
            $kinds = array_column(Alert::active(), 'kind');
            sort($kinds);
            $mail = Db::row('glpi_queuednotifications', ['name', 'body_text', 'recipient'], ['itemtype' => Alert::class], ['ORDER' => ['id DESC']]);
            return ($r['new'] === 2 && $kinds === ['budget_over', 'commitment_depleted'] && $queued() - $before === 2
                && $mail && $mail['recipient'] === 'admin@example.org' && str_contains((string) $mail['body_text'], 'dashboard.php') && !str_contains((string) $mail['body_text'], '##'))
                ?: json_encode([$r, $kinds, $queued() - $before, $mail]);
        });
        $this->check('alerts: not repeated while fresh, repeated after the configured days', static function () use ($queued) {
            $before = $queued();
            $same = Alert::evaluate();
            Db::update(Db::ALERTS, ['date_notified' => date('Y-m-d H:i:s', strtotime('-8 days'))], ['kind' => 'budget_over']);
            $again = Alert::evaluate();
            return ($same['new'] === 0 && $same['repeated'] === 0 && $again['repeated'] === 1 && $queued() - $before === 1) ?: json_encode([$same, $again, $queued() - $before]);
        });
        $this->check('alerts: closed when the situation ends; kinds can be switched off', static function () {
            Query::saveBudget('*', null);
            $r = Alert::evaluate();
            \Config::setConfigurationValues(Config::CONTEXT, ['alert_commitment' => 0]);
            $off = Alert::evaluate();
            \Config::setConfigurationValues(Config::CONTEXT, ['alert_commitment' => 1, 'alerts_enabled' => 0]);
            $disabled = Alert::evaluate();
            return ($r['closed'] === 1 && $r['active'] === 1 && $off['closed'] === 1 && $off['active'] === 0 && $disabled['new'] === 0) ?: json_encode([$r, $off, $disabled]);
        });
        [$CFG_GLPI['use_notifications'], $CFG_GLPI['notifications_mailing'], $CFG_GLPI['admin_email']] = $saved;
        Db::delete(Db::COMMITMENTS, ['name' => ['LIKE', 'Self-test%']]);
    }

    private function collectorChecks(): void
    {
        global $DB;

        foreach (Db::COLLECTED as $table) {
            Db::clear($table);
        }
        \Config::setConfigurationValues(Config::CONTEXT, [
            'tenant' => 'fake.example', 'client_id' => 'fake-id', 'client_secret' => 'fake-secret',
            'scopes' => '', 'tags' => 'system', 'backfill_months' => 3, 'refresh_days' => 35, 'request_pause' => 0,
            'collector_state' => '', 'collector_request' => '', 'alerts_enabled' => 0,
        ]);
        $log = [];
        $slept = 0;
        $fake = $this->fakeAzure($log);
        $sleep = static function (int $s) use (&$slept): void {
            $slept += $s;
        };
        $collector = static fn () => new Collector($fake, $sleep);
        $count = static fn (string $t): int => Db::count($t);

        $this->check('collector: secret is stored encrypted and read back', static function () {
            $raw = (string) \Config::getConfigurationValues(Config::CONTEXT, ['client_secret'])['client_secret'];
            return ($raw !== 'fake-secret' && Collector::secret() === 'fake-secret' && Collector::configured()) ?: 'secret handling';
        });
        $this->check('collector: first collection is due and full', function () use ($collector) {
            if (!Collector::due()) {
                return 'not due';
            }
            $r = $collector()->run(600, 1);
            $p = Collector::progress();
            return ($r['status'] === 'running' && $p && $p['full'] && $p['done'] === 1 && $p['total'] === 2 * (3 + 1 + 1 + 1 + 1 + 1)) ? true : 'unexpected queue: ' . json_encode([$r, $p]);
        });
        $this->check('collector: resumes until the end', function () use ($collector) {
            for ($i = 0; $i < 50 && Collector::state() !== null; $i++) {
                $r = $collector()->run(600);
            }
            $last = Db::row(Db::COLLECTIONS, [], [], ['ORDER' => ['id DESC']]);
            return (Collector::state() === null && $last['status'] === 'ok' && $last['mode'] === 'azure' && $last['date_end']) ? true : 'ended as ' . json_encode($last);
        });
        $this->check('collector: throttling was retried', static function () use (&$slept) {
            return $slept >= 1 ?: 'no retry';
        });
        $this->check('collector: daily cost stored, groups merged, page 2 read', static function () use ($count) {
            $days = (int) Db::value(Db::COSTS, Db::expr('COUNT(DISTINCT `day`) AS `v`'), ['subscription' => 'Fake A', 'service' => ['<>', 'Paged']]);
            $storage = (float) Db::value(Db::COSTS, 'amount', ['subscription' => 'Fake A', 'service' => 'Storage'], ['ORDER' => ['day DESC']]);
            $paged = Db::count(Db::COSTS, ['service' => 'Paged']);
            $subs = (int) Db::value(Db::COSTS, Db::expr('COUNT(DISTINCT `subscription`) AS `v`'));
            return ($days >= 59 && abs($storage - 3.0) < 0.001 && $paged === 1 && $subs === 2 && $count(Db::COSTS) === 2 * 2 * $days + 1)
                ?: json_encode([$days, $storage, $paged, $subs, $count(Db::COSTS)]);
        });
        $this->check('collector: resources, amortized cost, tags and Advisor', static function () use ($count) {
            $rg = Db::value(Db::RESOURCES, 'resource_group');
            $tags = array_column(Db::select(Db::TAGS, ['tag_value', 'amount'], ['subscription' => 'Fake A']), 'amount', 'tag_value');
            return ($count(Db::RESOURCES) === 2 && $rg === 'rg-one' && $count(Db::AMORTIZED) === 2 && count($tags) === 2 && isset($tags['(empty)'])
                && $count(Db::RECOMMENDATIONS) === 2 && $count(Db::SUBSCRIPTIONS) === 3)
                ?: json_encode([$count(Db::RESOURCES), $rg, $count(Db::AMORTIZED), $tags, $count(Db::RECOMMENDATIONS), $count(Db::SUBSCRIPTIONS)]);
        });
        $this->check('collector: resource tags (inventory)', static function () use ($count) {
            $row = Db::row(Db::INVENTORY, ['resource', 'tags']);
            return ($count(Db::INVENTORY) === 2 && str_ends_with((string) $row['resource'], '/virtualmachines/vm-01') && str_contains((string) $row['tags'], 'erp'))
                ?: json_encode([$count(Db::INVENTORY), $row]);
        });
        $this->check('collector: coverage shows everything collected', static function () {
            $cov = array_column(Query::coverage([])['coverage'], null, 'subscription');
            return ($cov['Fake A']['status'] === 'ok' && count((array) $cov['Fake A']['extras']) === 5 && $cov['Fake disabled']['status'] === 'waiting')
                ?: json_encode($cov);
        });
        $this->check('collector: idle until requested; incremental run does not duplicate', function () use ($collector, $count) {
            $before = $count(Db::COSTS);
            $idle = $collector()->run(600)['status'];
            Collector::request(false);
            $state = Query::state([])['collecting'];
            for ($i = 0; $i < 50; $i++) {
                $r = $collector()->run(600);
                if ($r['status'] !== 'running') {
                    break;
                }
            }
            return ($idle === 'idle' && $state === true && $r['status'] === 'ok' && $count(Db::COSTS) === $before && !Collector::requested())
                ?: json_encode([$idle, $state, $r, $before, $count(Db::COSTS)]);
        });
        $this->check('collector: a failing subscription does not stop the others', static function () use ($fake) {
            $inner = $fake;
            $broken = static function (string $m, string $u, array $h, ?string $b) use ($inner): array {
                return (str_contains($u, '/subscriptions/bbbb/providers/Microsoft.CostManagement'))
                    ? ['status' => 403, 'headers' => [], 'body' => '{"error":{"code":"AuthorizationFailed"}}'] : $inner($m, $u, $h, $b);
            };
            Collector::request(false);
            for ($i = 0; $i < 50; $i++) {
                $r = (new Collector($broken, static fn (int $s) => null))->run(600);
                if ($r['status'] !== 'running') {
                    break;
                }
            }
            $cov = array_column(Query::coverage([])['coverage'], null, 'subscription');
            return ($r['status'] === 'partial' && $cov['Fake B']['status'] === 'warning' && $cov['Fake B']['reason'] && $cov['Fake A']['status'] === 'ok')
                ?: json_encode([$r, $cov['Fake B']['status'] ?? null, $cov['Fake A']['status'] ?? null]);
        });
        $this->check('collector: wrong secret is reported without leaking it', function () {
            $bad = static fn (string $m, string $u, array $h, ?string $b): array => ['status' => 401, 'headers' => [], 'body' => '{"error":"invalid_client","error_description":"secret fake-secret is wrong"}'];
            Collector::request(false);
            $r = (new Collector($bad, static fn (int $s) => null))->run(600);
            $last = Db::row(Db::COLLECTIONS, [], [], ['ORDER' => ['id DESC']]);
            return ($r['status'] === 'error' && $last['status'] === 'error' && str_contains((string) $last['error'], 'invalid_client') && !str_contains((string) $last['error'], 'fake-secret')
                && Collector::state() === null) ?: json_encode([$r, $last['error']]);
        });
        $this->check('connection test: lists subscriptions and checks cost access', static function () use ($fake) {
            $r = (new Collector($fake, static fn (int $s) => null))->probe();
            $by = array_column($r['subscriptions'], null, 'id');
            return ($r['ok'] && count($by) === 3 && $by['aaaa']['costs'] === 'ok' && $by['cccc']['costs'] === 'skipped' && $by['cccc']['state'] === 'Disabled') ?: json_encode($r);
        });
        $this->check('connection test: reports a subscription without cost permission', static function () use ($fake) {
            $broken = static fn (string $m, string $u, array $h, ?string $b): array => str_contains($u, '/subscriptions/bbbb/providers/Microsoft.CostManagement')
                ? ['status' => 403, 'headers' => [], 'body' => '{"error":{"code":"AuthorizationFailed"}}'] : $fake($m, $u, $h, $b);
            $by = array_column((new Collector($broken, static fn (int $s) => null))->probe()['subscriptions'], null, 'id');
            return ($by['bbbb']['costs'] === 'denied' && str_contains($by['bbbb']['detail'], 'AuthorizationFailed') && $by['aaaa']['costs'] === 'ok') ?: json_encode($by);
        });
        $this->check('connection test: typed values are used, wrong secret is explained, nothing is collected', static function () use ($fake, $count) {
            $before = $count(Db::COLLECTIONS);
            \Config::setConfigurationValues(Config::CONTEXT, ['client_id' => '', 'client_secret' => '']);
            $empty = (new Collector($fake, static fn (int $s) => null))->probe();
            $typed = (new Collector($fake, static fn (int $s) => null))->probe('typed.example', 'typed-id', 'typed-secret');
            $bad = (new Collector(static fn (string $m, string $u, array $h, ?string $b): array => ['status' => 401, 'headers' => [], 'body' => '{"error":"invalid_client"}'], static fn (int $s) => null))
                ->probe('typed.example', 'typed-id', 'wrong');
            \Config::setConfigurationValues(Config::CONTEXT, ['client_id' => 'fake-id', 'client_secret' => 'fake-secret']);
            return (!$empty['ok'] && $empty['stage'] === 'settings' && $typed['ok'] && !$bad['ok'] && $bad['stage'] === 'authentication'
                && str_contains($bad['message'], 'invalid_client') && !str_contains($bad['message'], 'wrong') && $count(Db::COLLECTIONS) === $before)
                ?: json_encode([$empty, $typed['ok'], $bad]);
        });
        $this->check('schedule: days, hours and time zone', static function () {
            \Config::setConfigurationValues(Config::CONTEXT, ['collect_days' => '1,3', 'collect_hours' => '6,18', 'timezone' => 'UTC', 'collect_enabled' => 1]);
            $utc = new \DateTimeZone('UTC');
            $wed = new \DateTimeImmutable('2026-11-11 07:30', $utc);   // a Wednesday
            $thu = new \DateTimeImmutable('2026-11-12 10:00', $utc);
            $got = [Collector::slot(-1, $wed)?->format('D H'), Collector::slot(1, $wed)?->format('D H'), Collector::slot(-1, $thu)?->format('D H'), Collector::slot(1, $thu)?->format('D H')];
            \Config::setConfigurationValues(Config::CONTEXT, ['timezone' => 'America/Sao_Paulo']);
            $local = Collector::slot(-1, $wed)?->setTimezone($utc)->format('D H');   // 06h in São Paulo = 09h UTC: the last one before 07:30 UTC is Monday 18h local
            \Config::setConfigurationValues(Config::CONTEXT, ['collect_hours' => '']);
            $none = Collector::slot(-1, $wed);
            $due = Collector::due();
            return ($got === ['Wed 06', 'Wed 18', 'Wed 18', 'Mon 06'] && $local === 'Mon 21' && $none === null && $due === false) ?: json_encode([$got, $local, $none, $due]);
        });
        $this->check('schedule: saved from the form (checkbox lists, invalid values dropped)', static function () {
            Config::save(['_schedule' => 1, 'collect_days' => ['2', '9', 'x', '5'], 'timezone' => 'Not/AZone']);
            $s = Collector::schedule();
            $tz = Config::get('timezone');
            Config::save(['collect_days' => ['1', '2', '3', '4', '5', '6', '7'], 'collect_hours' => ['3'], 'timezone' => 'UTC']);
            return ($s === ['days' => [2, 5], 'hours' => []] && $tz === '' && Collector::schedule()['hours'] === [3]) ?: json_encode([$s, $tz]);
        });
        $this->check('pause: nothing runs while paused; cancel stops a collection in progress', static function () use ($collector) {
            Collector::request(false);
            \Config::setConfigurationValues(Config::CONTEXT, ['collect_enabled' => 0]);
            $paused = $collector()->run(600);
            $due = Collector::due();
            \Config::setConfigurationValues(Config::CONTEXT, ['collect_enabled' => 1]);
            $running = $collector()->run(600, 1);
            $canceled = Collector::cancel();
            $last = Db::row(Db::COLLECTIONS, ['status', 'date_end'], [], ['ORDER' => ['id DESC']]);
            return ($paused['status'] === 'paused' && $due === false && $running['status'] === 'running' && $canceled && Collector::state() === null
                && !Collector::requested() && $last['status'] === 'canceled' && $last['date_end'] && Collector::cancel() === false)
                ?: json_encode([$paused, $due, $running, $canceled, $last]);
        });
        $this->check('demonstration data is dropped by the first real collection', static function () use ($collector) {
            Demo::load(3, 'USD', false);
            $was = Demo::active() && !Demo::hasRealData();
            Collector::request(false);
            for ($i = 0; $i < 50; $i++) {
                $r = $collector()->run(600);
                if ($r['status'] !== 'running') {
                    break;
                }
            }
            $demo_left = Db::count(Db::COSTS, ['subscription' => ['LIKE', 'Demo%']]);
            return ($was && $r['status'] === 'ok' && !Demo::active() && Demo::hasRealData() && $demo_left === 0 && Demo::clear() === false) ?: json_encode([$was, $r, $demo_left]);
        });
        $this->check('collector: automatic action is registered', static fn () => countElementsInTable('glpi_crontasks', ['itemtype' => Collector::class, 'name' => 'Collect']) === 1 ?: 'not registered');
    }

    private function focusChecks(): void
    {
        $azure = Query::currency();
        $month = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
        $files = [];
        $file = static function (string $content, bool $gz = false) use (&$files): array {
            $path = (string) tempnam(GLPI_TMP_DIR, 'azc');
            file_put_contents($path, $gz ? gzencode($content) : $content);
            $files[] = $path;
            return [$path => basename($path) . ($gz ? '.csv.gz' : '.csv')];
        };
        $head = "ProviderName,ChargePeriodStart,BilledCost,EffectiveCost,BillingCurrency,ServiceName,SubAccountId,SubAccountName,ResourceId,Tags\n";
        $arn = 'arn:aws:rds:us-east-1:1:db:Self-Test-DB';
        $aws = "AWS,{$month}-01T00:00:00Z,10.5,9,USD,Amazon RDS,111,Self AWS,{$arn},\"{\"\"System\"\":\"\"erp\"\"}\"\n"
            . "AWS,{$month}-02T00:00:00Z,1.5E1,15,USD,Amazon S3,111,Self AWS,,{}\n";
        $gcp = "Google Cloud,{$month}-03 00:00:00 UTC,7,7,{$azure},Compute Engine,p-1,Self GCP,//compute/vm-1,\"[{\"\"key\"\":\"\"system\"\",\"\"value\"\":\"\"web\"\"}]\"\n";
        $sum = static fn (string $provider): float => (float) Db::value(Db::COSTS, Db::agg('SUM', 'amount', 'v'), ['provider' => $provider]);
        $before = $sum('azure');
        $commitment = Query::saveCommitment(0, 'Self-test focus', 1e9, '2000-01-01', null);
        $consumed = static fn (): float => array_column(Query::commitmentList($azure), 'consumed', 'id')[$commitment];
        $consumed_before = $consumed();

        $this->check('focus: import of two clouds, plain and gzip', static function () use ($file, $head, $aws, $gcp, $sum, $before) {
            $done = Focus::import($file($head . $aws) + $file($head . $gcp, true));
            return ($done['aws']['rows'] === 2 && $done['gcp']['rows'] === 1 && abs($sum('aws') - 25.5) < 0.001 && abs($sum('gcp') - 7) < 0.001 && $sum('azure') === $before)
                ?: json_encode([$done, $sum('aws'), $sum('gcp')]);
        });
        $this->check('focus: importing again replaces the months', static function () use ($file, $head, $aws, $sum) {
            Focus::import($file($head . $aws));
            return (abs($sum('aws') - 25.5) < 0.001 && abs($sum('gcp') - 7) < 0.001) ?: json_encode([$sum('aws'), $sum('gcp')]);
        });
        $this->check('focus: provider filter and currency', static function () use ($azure, $month) {
            $q = ['from' => "{$month}-01", 'to' => date('Y-m-d'), 'provider' => 'aws'];
            $d = Query::data($q);
            $state = Query::state(['provider' => 'aws']);
            return ($d['currency'] === 'USD' && abs($d['total'] - 25.5) < 0.001 && $state['subscriptions'] === ['Self AWS']
                && count($state['providers']) === 3 && Query::currency() === $azure && ($azure === 'USD' || $d['commitments'] === []))
                ?: json_encode([$d['currency'], $d['total'], $state['subscriptions'], Query::currency()]);
        });
        $this->check('focus: resources, tags and mandatory tags', static function () use ($month) {
            \Config::setConfigurationValues(Config::CONTEXT, ['mandatory_tags' => 'system']);
            $q = ['from' => "{$month}-01", 'to' => date('Y-m-d'), 'provider' => 'aws'];
            $r = Query::resources($q);
            \Config::setConfigurationValues(Config::CONTEXT, ['mandatory_tags' => '']);
            $t = Query::tags($q);
            return ($r['resources'] === 1 && $r['items'][0]['name'] === 'self-test-db' && $r['items'][0]['missing'] === [] && $r['compliance']['ok'] === 1
                && $t['keys'][0]['v'] === 10.5) ?: json_encode([$r, $t]);
        });
        $this->check('focus: other clouds do not consume commitments', static fn () => abs($consumed() - $consumed_before) < 0.001 ?: 'consumption changed');
        $this->check('focus: not the last collection of the panel', static function () {
            return Query::state([])['last_collection']['mode'] !== 'focus' ?: 'import shown as collection';
        });
        $this->check('focus: invalid files refused, nothing written', static function () use ($file, $head, $aws, $sum) {
            $refused = 0;
            $bad = [
                $head . $aws . "Microsoft,2026-01-01,1,1,USD,x,s,s,,{}\n",
                $head . $aws . "AWS,2026-01-01,abc,1,USD,x,s,s,,{}\n",
                $head . $aws . "AWS,2026-13-01,1,1,USD,x,s,s,,{}\n",
                $head . $aws . "AWS,2026-01-01,1\n",
                $head . $aws . "AWS,2026-01-01,1,1,USD," . str_repeat('x', 70000) . ",s,s,,{}\n",
                "ProviderName,BilledCost\nAWS,1\n",
                $head,
            ];
            foreach ($bad as $content) {
                try {
                    Focus::import($file($content));
                } catch (\InvalidArgumentException) {
                    $refused++;
                }
            }
            return ($refused === count($bad) && abs($sum('aws') - 25.5) < 0.001) ?: "{$refused} refused, " . $sum('aws');
        });
        $this->check('focus: demonstration data is discarded', static function () use ($file, $head, $aws, $sum) {
            Demo::load(2, 'USD', false);
            Focus::import($file($head . $aws));
            return (!Demo::active() && $sum('azure') === 0.0 && abs($sum('aws') - 25.5) < 0.001) ?: json_encode([Demo::active(), $sum('azure'), $sum('aws')]);
        });
        $this->check('text "null" is stored as text', static function () use ($file, $head, $month) {
            Focus::import($file($head . "AWS,{$month}-01,1,1,USD,NULL,222,null,r-null,\"{\"\"k\"\":\"\"null\"\"}\"\n"));
            return (Db::value(Db::TAGS, 'tag_value', ['scope' => 'focus/aws/222']) === 'null'
                && Db::value(Db::COSTS, 'service', ['scope' => 'focus/aws/222']) === 'NULL') ?: 'turned into NULL';
        });
        $this->check('CSV export: no cell runs as a formula', static function () use ($file, $head, $month) {
            Focus::import($file($head . "AWS,{$month}-01,-5,-5,USD,@SUM(A1),333,=1+1,,\n"));
            $row = array_values(array_filter(Query::export(['from' => "{$month}-01", 'to' => date('Y-m-d')]), static fn ($r) => str_contains((string) $r[1], '1+1')))[0] ?? [];
            return ($row && $row[1] === "'=1+1" && $row[2] === "'@SUM(A1)" && $row[3] === '-' && $row[5] === '-5') ?: json_encode($row);
        });
        $this->check('contract name only for who may read the contract', static function () use ($commitment) {
            global $DB;
            $DB->insert('glpi_contracts', ['name' => 'Self-test contract', 'entities_id' => 0]);
            Query::linkCommitment($commitment, (int) $DB->insertId());
            $name = static fn () => array_column(Query::commitmentList(Query::currency()), 'contract', 'id')[$commitment];
            $session = $_SESSION;
            try {
                $_SESSION['glpiactiveentities'] = [0];
                $_SESSION['glpiactiveentities_string'] = "'0'";
                $_SESSION['glpiactive_entity'] = 0;
                $_SESSION['glpiID'] = 2;
                $_SESSION['glpiactiveprofile'] = [Cost::$rightname => READ, 'interface' => 'central'];
                $hidden = $name();
                $_SESSION['glpiactiveprofile']['contract'] = READ;
                $shown = $name();
            } finally {
                $_SESSION = $session;
            }
            return ($hidden === null && $shown === 'Self-test contract') ?: json_encode([$hidden, $shown]);
        });
        $this->check('collector: token never sent outside Azure', static function () {
            $sent = [];
            $collector = new Collector(static function (string $m, string $url) use (&$sent): array {
                $sent[] = $url;
                $token = str_contains($url, 'login.microsoftonline.com') ? '{"access_token":"fake","expires_in":3600}' : '{}';
                return ['status' => 200, 'headers' => [], 'body' => $token];
            }, static fn (int $s) => null);
            $arm = new \ReflectionMethod($collector, 'arm');
            $refused = 0;
            $bad = ['https://management.azure.com.example.org/next', 'https://management.azure.com:443@example.org/next',
                'https://management.azure.com:8443/next', 'http://management.azure.com/next'];
            foreach ($bad as $url) {
                try {
                    $arm->invoke($collector, $url);
                } catch (\RuntimeException) {
                    $refused++;
                }
            }
            if ($refused !== count($bad) || $sent !== []) {
                return "{$refused} refused, sent: " . implode(' ', $sent);
            }
            // the requests of a token are made before the one under test
            $arm->invoke($collector, 'https://management.azure.com:443/subscriptions?$skiptoken=1');
            return in_array('https://management.azure.com:443/subscriptions?$skiptoken=1', $sent, true) ?: 'port 443 refused';
        });
        $this->check('focus: only CSV files, by name and by real type', static function () use ($file, $head) {
            $binary = (string) tempnam(GLPI_TMP_DIR, 'azc');
            file_put_contents($binary, random_bytes(64) . "\0\0");
            $text = (string) array_key_first($file($head));
            $refused = 0;
            foreach ([[$binary => 'costs.csv'], [$text => 'costs.exe']] as $set) {
                try {
                    Focus::import($set);
                } catch (\InvalidArgumentException) {
                    $refused++;
                }
            }
            unlink($binary);
            return $refused === 2 ?: "{$refused} refused";
        });
        $this->check('legacy SQLite import replaces the Azure data and keeps the FOCUS files', static function () use ($file, $head, $aws) {
            if (!extension_loaded('sqlite3')) {
                return true;
            }
            Focus::import($file($head . $aws));
            $path = (string) tempnam(GLPI_TMP_DIR, 'azc');
            $lite = new \SQLite3($path);
            $lite->exec("CREATE TABLE custo (dia TEXT, escopo TEXT, assinatura TEXT, servico TEXT, grupo TEXT, moeda TEXT, valor REAL);
                INSERT INTO custo VALUES ('2026-01-01', '/subscriptions/x', 'Legacy', 'VM', 'rg', 'USD', 5.5), ('2026-01-02', '/subscriptions/x', 'Legacy', 'VM', 'rg', 'USD', 6);
                CREATE TABLE orcamento (assinatura TEXT, valor REAL); INSERT INTO orcamento VALUES ('Legacy', 50);");
            $lite->close();
            Db::clear(Db::BUDGETS);
            $done = Importer::fromSqlite($path);
            unlink($path);
            return ($done[Db::COSTS] === 2 && Db::count(Db::COSTS, ['provider' => 'azure']) === 2 && Db::count(Db::COSTS, ['provider' => 'aws']) > 0
                && ($done[Db::BUDGETS] ?? 0) === 1) ?: json_encode([$done, Db::count(Db::COSTS, ['provider' => 'azure']), Db::count(Db::COSTS, ['provider' => 'aws'])]);
        });
        $this->check('focus: preview writes nothing and says what it replaces', static function () use ($file, $head, $aws) {
            Focus::import($file($head . $aws));
            $before = Db::count(Db::COSTS);
            $preview = Focus::import($file($head . $aws), true);
            $lines = Focus::describe($preview);
            return (Db::count(Db::COSTS) === $before && ($preview['aws']['replaces'] ?? 0) === 2
                && str_contains($lines[0], 'AWS') && str_contains($lines[0], '2')) ?: json_encode([$before, $preview]);
        });
        Query::deleteCommitment($commitment);
        array_map('unlink', $files);
    }

    private function entityChecks(): void
    {
        global $DB;

        $month = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
        $path = (string) tempnam(GLPI_TMP_DIR, 'azc');
        file_put_contents($path, "ProviderName,ChargePeriodStart,BilledCost,BillingCurrency,ServiceName,SubAccountId,SubAccountName,ResourceId\n"
            . "AWS,{$month}-05,40,USD,Amazon S3,999,Other AWS,arn:aws:s3:::bucket-hidden\n");
        Focus::import([$path => 'entities.csv']);
        unlink($path);
        $hiddenScope = 'focus/aws/999';
        $make = static function (string $name, int $parent) use ($DB): int {
            $DB->insert('glpi_entities', ['name' => $name, 'entities_id' => $parent, 'completename' => $name, 'level' => $parent ? 2 : 1]);
            return (int) $DB->insertId();
        };
        $ea = $make('azc-a', 0);
        $eb = $make('azc-b', 0);
        $child = $make('azc-a-child', $ea);
        $saved = $_SESSION;
        $as = static function (array $active, array $parents = []): void {
            $_SESSION['glpiactiveentities'] = $active;
            $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $active) . "'";
            $_SESSION['glpiactive_entity'] = $active[0];
            $_SESSION['glpiparententities'] = $parents;
            $_SESSION['glpishowallentities'] = 0;
            $_SESSION['glpiID'] = 2;
            $_SESSION['glpiactiveprofile'] = ['computer' => READ | UPDATE, 'contract' => READ, Cost::$rightname => READ | UPDATE,
                Config::RIGHT => READ | UPDATE, 'interface' => 'central'];
        };
        $q = ['from' => "{$month}-01", 'to' => date('Y-m-d'), 'provider' => 'aws'];
        $total = static fn (array $extra = []) => Query::data($q + $extra)['total'];
        // every other AWS account of the earlier checks counts as the user's own
        $own = (float) Db::value(Db::COSTS, Db::agg('SUM', 'amount', 'v'), ['provider' => 'aws', 'NOT' => ['scope' => $hiddenScope], ['day' => ['>=', "{$month}-01"]]]);
        $other = (float) Db::value(Db::COSTS, Db::agg('SUM', 'amount', 'v'), ['scope' => $hiddenScope]);
        $set = static fn (int $entity, int $recursive) => Db::upsert(Db::ENTITIES, ['entities_id' => $entity, 'is_recursive' => $recursive], ['scope' => $hiddenScope]);

        try {
            $as([$eb]);
            $this->check('entities: nothing assigned, everybody sees everything', static function () use ($total, $own, $other) {
                return (Entities::hidden() === [] && abs($total() - ($own + $other)) < 0.01) ?: json_encode([Entities::hidden(), $total(), $own, $other]);
            });
            $set($ea, 0);
            $this->check('entities: a scope of another entity is left out of every view', static function () use ($total, $own, $q, $hiddenScope) {
                $mine = Query::resources($q);
                $state = Query::state($q);
                $export = array_column(Query::export($q), 1);
                $csv = implode('|', $export);
                return (Entities::hidden() === [$hiddenScope] && abs($total() - $own) < 0.01
                    && !in_array('Other AWS', $state['subscriptions'], true) && !str_contains($csv, 'Other AWS')
                    && !str_contains(json_encode($mine), 'bucket-hidden') && !str_contains(json_encode(Query::tags($q)), 'Other AWS')
                    && !str_contains(json_encode(Query::detail($q)), 'Other AWS') && !str_contains(json_encode(Query::variation($q)), 'Other AWS'))
                    ?: json_encode([Entities::hidden(), $total(), $own]);
            });
            $this->check('entities: budget total, commitments and the collection log are for who sees everything', static function () {
                $keys = array_column(Query::budgetList(Query::currency()), 'k');
                $cov = Query::coverage([]);
                $refused = 0;
                foreach (
                    [static fn () => Query::saveBudget('*', 10.0), static fn () => Query::saveBudget('Other AWS', 10.0),
                    static fn () => Query::saveCommitment(0, 'x', 10.0, null, null), static fn () => Query::deleteCommitment(1),
                    static fn () => Query::linkCommitment(1, 0)] as $try
                ) {
                    try {
                        $try();
                    } catch (\InvalidArgumentException) {
                        $refused++;
                    }
                }
                return (!in_array('*', $keys, true) && Query::commitmentList(Query::currency()) === [] && $cov['collections'] === [] && $cov['alerts'] === [] && $refused === 5)
                    ?: json_encode([$keys, $cov['collections'], $refused]);
            });
            $this->check('entities: a hidden resource is not listed in the tab of a visible asset', static function () use ($DB, $q, $as, $eb) {
                $DB->insert('glpi_computers', ['name' => 'azc-vm', 'entities_id' => 0]);
                $id = (int) $DB->insertId();
                $as([0]);
                $_SESSION['glpishowallentities'] = 1;
                Link::set('arn:aws:s3:::bucket-hidden', \Computer::class, $id);
                $computer = new \Computer();
                $computer->getFromDB($id);
                $full = AssetTab::render($computer);
                $_SESSION['glpishowallentities'] = 0;
                $as([$eb]);
                $hidden = AssetTab::render($computer);
                return (str_contains($full, 'bucket-hidden') && !str_contains($hidden, 'bucket-hidden')) ?: 'tab leaks the resource';
            });
            $this->check('entities: who sees the entity sees the scope; child entities only when recursive', static function () use ($as, $set, $ea, $child, $total, $own, $other, $hiddenScope) {
                $as([$ea]);
                $direct = Entities::hidden() === [] && abs($total() - ($own + $other)) < 0.01;
                $as([$child], [0, $ea]);
                $not_recursive = Entities::hidden() === [$hiddenScope];
                $set($ea, 1);
                $recursive = Entities::hidden() === [];
                return ($direct && $not_recursive && $recursive) ?: json_encode([$direct, $not_recursive, $recursive]);
            });
            $this->check('entities: the settings form assigns only entities the user can reach', static function () use ($as, $ea, $eb, $child, $hiddenScope) {
                $as([$ea]);
                $post = static fn (int $entity, ?int $recursive) => ['scope' => [0 => $hiddenScope, 1 => 'not/a/scope'], 'entities_id' => [0 => $entity, 1 => $ea],
                    'is_recursive' => $recursive ? [0 => 1] : []];
                $refused = Entities::save($post($eb, 1));
                $kept = (int) Db::value(Db::ENTITIES, 'entities_id', ['scope' => $hiddenScope]);
                $done = Entities::save($post($ea, 0));
                $row = Db::row(Db::ENTITIES, [], ['scope' => $hiddenScope]);
                $as([0, $ea, $eb, $child]);
                Entities::save($post(0, 1));
                return ($refused === 0 && $kept === $ea && $done === 1 && (int) $row['is_recursive'] === 0 && !Db::exists(Db::ENTITIES, ['scope' => $hiddenScope]))
                    ?: json_encode([$refused, $kept, $done, $row]);
            });
            $this->check('entities: the automatic actions and the console see everything', static function () use ($set, $ea, $saved) {
                $set($ea, 0);
                $keep = $_SESSION;
                $_SESSION = $saved;
                unset($_SESSION['glpiID']);
                $none = Entities::hidden() === [];
                $_SESSION = $keep;
                return $none ?: 'restricted without a user';
            });
        } finally {
            $_SESSION = $saved;
        }
    }

    private function versionChecks(): void
    {
        $answer = static fn (int $status, string $body) => static fn () => ['status' => $status, 'headers' => [], 'body' => $body];
        $calls = 0;
        $count = static function (callable $transport) use (&$calls): callable {
            return static function () use ($transport, &$calls) {
                $calls++;
                return $transport();
            };
        };
        Version::forget();
        $this->check('version box: update found, link only to GitHub', function () use ($answer, $count, &$calls) {
            $s = Version::status($count($answer(200, '{"tag_name":"v99.0.0","html_url":"https://github.com/maguiar72/glpi-azurecost/releases/tag/v99.0.0"}')));
            $again = Version::status($count($answer(500, '')));
            return ($s['state'] === 'update' && $s['latest'] === '99.0.0' && str_starts_with((string) $s['url'], 'https://github.com/')
                && $again['state'] === 'update' && $calls === 1) ?: json_encode([$s, $calls]);
        });
        Version::forget();
        $this->check('version box: a link elsewhere is dropped, an old release is "up to date"', function () use ($answer, $count) {
            $s = Version::status($count($answer(200, '{"tag_name":"0.0.1","html_url":"https://example.org/x"}')));
            return ($s['state'] === 'current' && $s['url'] === null) ?: json_encode($s);
        });
        Version::forget();
        $this->check('version box: failures give a reason, wait an hour, never break the page', function () use ($answer, $count, &$calls) {
            $calls = 0;
            $a = Version::status($count(static fn () => throw new \RuntimeException('down')));
            $b = Version::status($count($answer(200, '{"tag_name":"v9.9.9"}')));
            Version::forget();
            $c = Version::status($count($answer(403, '{}')));
            Version::forget();
            $d = Version::status($count($answer(200, 'not json')));
            return ($a['state'] === 'unknown' && $a['reason'] === 'unreachable' && $b['state'] === 'unknown' && $calls === 3
                && $c['reason'] === 'limit' && $d['reason'] === 'unreadable') ?: json_encode([$a, $b, $c, $d, $calls]);
        });
        Version::forget();
        $this->check('version box: turned off, no request at all', function () use ($count, &$calls) {
            \Config::setConfigurationValues(Config::CONTEXT, ['version_check' => 0]);
            $calls = 0;
            $s = Version::status($count(static fn () => ['status' => 200, 'headers' => [], 'body' => '{}']));
            \Config::setConfigurationValues(Config::CONTEXT, ['version_check' => 1]);
            return ($s['reason'] === 'disabled' && $calls === 0) ?: json_encode([$s, $calls]);
        });
        Version::forget();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        global $DB;
        $this->out = $output;

        $this->check('tables exist', static function () use ($DB) {
            $missing = array_filter(Db::ALL, static fn ($t) => !$DB->tableExists($t));
            return $missing ? 'missing: ' . implode(', ', $missing) : true;
        });
        $this->check('rights registered', static fn () => countElementsInTable('glpi_profilerights', ['name' => Cost::$rightname]) > 0
            && countElementsInTable('glpi_profilerights', ['name' => Config::RIGHT]) > 0 ?: 'rights not found');
        $this->check('viewer profile: read-only panel', static function () {
            $id = (int) Config::get('profile_viewer_id');
            $r = array_column(Db::select('glpi_profilerights', ['name', 'rights'], ['profiles_id' => $id, 'name' => [Cost::$rightname, Config::RIGHT]]), 'rights', 'name');
            return ($id > 0 && (int) ($r[Cost::$rightname] ?? -1) === READ && (int) ($r[Config::RIGHT] ?? -1) === 0) ?: 'got ' . json_encode($r);
        });
        $this->check('administrator profile: panel update + settings', static function () {
            $id = (int) Config::get('profile_admin_id');
            $r = array_column(Db::select('glpi_profilerights', ['name', 'rights'], ['profiles_id' => $id, 'name' => [Cost::$rightname, Config::RIGHT]]), 'rights', 'name');
            return ($id > 0 && (int) ($r[Cost::$rightname] ?? -1) === (READ | UPDATE) && (int) ($r[Config::RIGHT] ?? -1) === (READ | UPDATE)) ?: 'got ' . json_encode($r);
        });
        $this->check('translations add no markup, address or script', static function () {
            $bad = [];
            foreach ((array) glob(dirname(__DIR__, 2) . '/locales/*.po') as $po) {
                preg_match_all('/^msgid "(.*)"\nmsgstr "(.*)"$/m', (string) file_get_contents($po), $pairs, PREG_SET_ORDER);
                foreach ($pairs as [, $id, $text]) {
                    preg_match_all('~<[a-z/!]|https?://|javascript:|\bon[a-z]+=|##|&#?\w+;~i', $id === '' ? '' : $text, $found);
                    foreach ($found[0] as $token) {
                        if (!str_contains($id, $token)) {
                            $bad[] = basename($po) . ": {$id}";
                        }
                    }
                }
            }
            return $bad ? implode(' | ', $bad) : true;
        });
        $this->check('script strings are all defined', static function () {
            $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/js/azurecost.js');
            preg_match_all("/\\bt\\('([a-z0-9_]+)'\\s*[,)]/i", $js, $m);
            $missing = array_diff(array_unique($m[1]), array_keys(Panel::strings()));
            return $missing ? 'missing: ' . implode(', ', $missing) : true;
        });

        $DB->beginTransaction();
        try {
            $this->check('demo data loads', static fn () => Demo::load(14, 'USD', false) > 1000 ?: 'too few rows');
            $q = ['from' => date('Y-m-01', strtotime('-2 months')), 'to' => date('Y-m-d')];
            $this->check('state', static fn () => Query::state([])['mode'] === 'demo' && count(Query::state([])['subscriptions']) === 2 ?: 'unexpected state');
            $this->check('data: totals are consistent', static function () use ($q) {
                $d = Query::data($q);
                $sum = array_sum(array_column($d['by_day'], 'v'));
                return ($d['total'] > 0 && abs($sum - $d['total']) < 1 && abs(array_sum(array_column($d['by_subscription'], 'v')) - $d['total']) < 1)
                    ?: "total {$d['total']} vs sum {$sum}";
            });
            $this->check('data: subscription filter', static function () use ($q) {
                $all = Query::data($q)['total'];
                $one = Query::data($q + ['subscription' => 'Demo - Staging'])['total'];
                return ($one > 0 && $one < $all) ?: "{$one} / {$all}";
            });
            $this->check('detail', static fn () => count(Query::detail($q)['by_service']) === 10 ?: 'expected 10 services');
            $this->check('variation', static function () {
                $v = Query::variation([]);
                return (count($v['yearly']) === 12 && count($v['services']['months']) === Config::int('trend_months') && $v['month']['service']) ? true : 'unexpected variation';
            });
            $this->check('resources and search', static function () use ($q) {
                $all = Query::resources($q);
                $some = Query::resources($q + ['search' => 'storage']);
                $none = Query::resources($q + ['search' => '100%_nothing']);
                return ($all['resources'] === 20 && $some['resources'] === 2 && $none['resources'] === 0)
                    ?: "{$all['resources']} / {$some['resources']} / {$none['resources']}";
            });
            $this->check('mandatory tags: missing ones counted, keys not case sensitive', static function () use ($q) {
                \Config::setConfigurationValues(Config::CONTEXT, ['mandatory_tags' => 'System, Owner']);
                $c = Query::resources($q)['compliance'];
                \Config::setConfigurationValues(Config::CONTEXT, ['mandatory_tags' => '']);
                [$system, $owner] = $c['tags'];
                return ($c['checked'] === 20 && $c['unknown'] === 0 && $system['n'] === 0 && $owner['n'] > 0 && $c['ok'] === 20 - $owner['n'] && Query::resources($q)['compliance'] === null)
                    ?: json_encode($c);
            });
            $this->check('asset link: suggestion by name, link, tab, unlink and refusals', static function () use ($q) {
                global $DB;
                $resource = Query::resources($q)['items'][0];
                $DB->insert('glpi_computers', ['name' => strtoupper($resource['name']), 'entities_id' => 0]);
                $id = (int) $DB->insertId();
                $session = $_SESSION;
                $_SESSION['glpiactiveentities'] = [0];
                $_SESSION['glpiactiveentities_string'] = "'0'";
                $_SESSION['glpiactive_entity'] = 0;
                $_SESSION['glpiactiveprofile'] = ['computer' => READ | UPDATE, Cost::$rightname => READ | UPDATE, 'interface' => 'central'];
                $_SESSION['glpiID'] = 2;
                try {
                    $suggested = Link::suggestions([$resource['name']])[mb_strtolower($resource['name'])]['items_id'] ?? null;
                    Link::set($resource['id'], \Computer::class, $id);
                    $linked = Link::map()[$resource['id']] ?? null;
                    $computer = new \Computer();
                    $computer->getFromDB($id);
                    $html = AssetTab::render($computer);
                    $refused = 0;
                    foreach ([[$resource['id'], \User::class, 2], ['/not/a/resource', \Computer::class, $id]] as [$r, $type, $items_id]) {
                        try {
                            Link::set($r, $type, $items_id);
                        } catch (\InvalidArgumentException) {
                            $refused++;
                        }
                    }
                    Link::remove($resource['id']);
                    return ($suggested === $id && $linked && str_contains($html, 'name="unlink"') && str_contains($html, htmlescape($resource['name'])) && $refused === 2 && !isset(Link::map()[$resource['id']]))
                        ?: json_encode([$suggested, $id, $linked, $refused]);
                } finally {
                    $_SESSION = $session;
                }
            });
            $this->check('tags', static function () use ($q) {
                $t = Query::tags($q + ['key' => 'system']);
                return (count($t['keys']) === 2 && count($t['values']) === 2) ?: json_encode([count($t['keys']), count($t['values'])]);
            });
            $this->check('savings', static fn () => Query::savings([])['count'] === 2 && Query::savings([])['months'] ? true : 'unexpected savings');
            $this->check('coverage', static fn () => count(Query::coverage([])['coverage']) === 2 && Query::coverage([])['coverage'][0]['status'] === 'ok' ?: 'unexpected coverage');
            $this->check('budget: save, status and removal', static function () {
                Query::saveBudget('*', 1.0);
                $over = Query::budgets([])['budgets'][0]['status'];
                Query::saveBudget('*', 1e9);
                $ok = Query::budgets([])['budgets'][0]['status'];
                Query::saveBudget('*', null);
                $none = Query::budgets([])['budgets'][0]['status'];
                return ($over === 'over' && $ok === 'ok' && $none === 'none') ?: "{$over}/{$ok}/{$none}";
            });
            $this->check('budget: unknown subscription refused', static function () {
                try {
                    Query::saveBudget('does not exist', 10.0);
                } catch (\InvalidArgumentException) {
                    return true;
                }
                return 'accepted';
            });
            $this->check('commitment: create, compute, update, delete', static function () {
                $id = Query::saveCommitment(0, 'Self-test', 100.0, date('Y-m-d', strtotime('-60 days')), date('Y-m-d', strtotime('+300 days')));
                $c = array_values(array_filter(Query::commitments([])['commitments'], static fn ($x) => $x['id'] === $id))[0] ?? null;
                if (!$c || $c['status'] !== 'depleted' || $c['consumed'] <= 100) {
                    return 'unexpected: ' . json_encode($c);
                }
                Query::saveCommitment($id, 'Self-test', 1e9, null, null);
                $c = array_values(array_filter(Query::commitments([])['commitments'], static fn ($x) => $x['id'] === $id))[0];
                Query::deleteCommitment($id);
                return ($c['status'] === 'ok' && !$c['start_set'] && $c['balance'] > 0) ?: 'unexpected after update: ' . json_encode($c);
            });
            $this->check('commitment: invalid dates refused', static function () {
                try {
                    Query::saveCommitment(0, 'x', 10.0, '2026-02-01', '2026-01-01');
                } catch (\InvalidArgumentException) {
                    return true;
                }
                return 'accepted';
            });
            $this->check('invalid date refused', static function () {
                try {
                    Query::data(['from' => '2026-13-45']);
                } catch (\InvalidArgumentException) {
                    return true;
                }
                return 'accepted';
            });
            $this->check('CSV export', static fn () => count(Query::export($q)) > 100 ?: 'too few rows');
            $this->phase3Checks();
            $this->collectorChecks();
            $this->focusChecks();
            $this->entityChecks();
            $this->versionChecks();
            $this->check('panel renders', static function () {
                $html = TemplateRenderer::getInstance()->render('@azurecost/dashboard.html.twig', Panel::context());
                return (str_contains($html, 'id="azc-boot"') && str_contains($html, 'azc-view-collection')) ?: 'markers not found';
            });
            $this->check('settings form renders', static function () {
                $_SESSION['glpiactive_entity'] ??= 0;   // the entity dropdowns read it
                $html = TemplateRenderer::getInstance()->render('@azurecost/config.html.twig', [
                    'title' => Config::title(), 'p' => Config::forForm(), 'sections' => ['management' => 'Management'], 'panel_url' => '#', 'profiles' => [], 'has_secret' => false, 'secret_from_env' => false,
                    'status' => Collector::status(), 'schedule' => Collector::schedule(), 'weekdays' => [1 => 'Monday'], 'timezones' => ['' => 'GLPI'],
                    'subscriptions' => [['id' => 'aaaa', 'name' => 'Fake A']], 'import_url' => '#', 'entities_url' => '#', 'entity_rows' => Entities::rows(), 'upload_limit' => '2M', 'version' => Version::status(static fn () => ['status' => 500, 'headers' => [], 'body' => '']), 'demo' => ['active' => false, 'real' => false], 'js_url' => '#', 'css_url' => '#', 'boot_json' => '{}',
                ]);
                return (str_contains($html, 'name="refresh_seconds"') && str_contains($html, 'name="client_secret"') && !str_contains($html, 'fake-secret')
                    && str_contains($html, 'id="azc-test"') && str_contains($html, 'name="collect_hours[]"') && str_contains($html, 'value="/subscriptions/aaaa"') && str_contains($html, 'data-action="demo_load"')) ?: 'field not found';
            });
        } finally {
            $DB->rollBack();
        }
        $this->check('nothing persisted by the test', static fn () => Db::count(Db::COMMITMENTS, ['name' => 'Self-test']) === 0 ?: 'leftover rows');

        $output->writeln($this->failures ? "<error>{$this->failures} check(s) failed.</error>" : '<info>All checks passed.</info>');
        return $this->failures ? self::FAILURE : self::SUCCESS;
    }
}
