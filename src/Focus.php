<?php

namespace GlpiPlugin\Azurecost;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Imports cost and usage files in the FOCUS format (focus.finops.org), CSV or CSV.GZ, from
 * providers other than Azure (Azure is collected through its API: importing it would count twice).
 * Each import replaces, per account, the months it contains, so it can be repeated. A month split
 * into several files must be imported with all of them at once.
 */
final class Focus
{
    private const NAMES = ['azure' => 'Azure', 'aws' => 'AWS', 'gcp' => 'Google Cloud', 'oracle' => 'Oracle Cloud'];
    private const MAX_LINE = 65536;           // bytes of one line
    private const MAX_BYTES = 2147483648;     // bytes read from one file after decompression
    private const REQUIRED = ['ChargePeriodStart', 'BilledCost', 'BillingCurrency', 'ServiceName'];

    public static function provider(string $name): string
    {
        $n = mb_strtolower(trim($name));
        foreach (['aws' => '/\b(aws|amazon)\b/', 'gcp' => '/\bgoogle\b/', 'azure' => '/\b(microsoft|azure)\b/', 'oracle' => '/\boracle\b/'] as $key => $re) {
            if (preg_match($re, $n)) {
                return $key;
            }
        }
        return substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', $n), '-'), 0, 40);
    }

    public static function providerName(string $key): string
    {
        return self::NAMES[$key] ?? ucfirst($key);
    }

    /** Tags as a JSON object, or as a list of {key, value} (BigQuery); null when unreadable. */
    private static function tags(string $raw): ?array
    {
        if ($raw === '' || strcasecmp($raw, 'null') === 0) {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        $out = [];
        foreach ($data as $key => $value) {
            if (is_int($key)) {
                if (!is_array($value) || !isset($value['key'])) {
                    return null;
                }
                [$key, $value] = [$value['key'], $value['value'] ?? ''];
            }
            $out[mb_substr((string) $key, 0, 255)] = is_string($value) ? $value : (string) json_encode($value);
        }
        return $out;
    }

    /**
     * @param array<string,string> $files path => name shown in error messages
     * @return array<string, array{rows:int, accounts:int, from:string, to:string, totals:array<string,float>}> per provider
     * @throws InvalidArgumentException nothing is written when any row is invalid
     */
    public static function import(array $files, bool $dryRun = false): array
    {
        $uid = static fn (string ...$p): string => sha1(implode('|', $p));
        $cut = static fn (string $v): string => mb_substr($v, 0, 255);
        $costs = $resources = $tags = $amortized = $inventory = $replace = $summary = [];
        $add = static function (array &$set, string $key, array $row, float $amount): void {
            $set[$key] ??= [...$row, 0.0];
            $set[$key][count($row)] += $amount;
        };
        $lines = 0;

        foreach ($files as $path => $label) {
            $fail = static function (int $line, string $why) use ($label): never {
                throw new InvalidArgumentException(sprintf(__('%1$s, line %2$d: %3$s', 'azurecost'), $label, $line, $why));
            };
            self::checkFile($path, $label);
            // gzopen also reads files that are not compressed
            $in = is_file($path) ? gzopen($path, 'rb') : false;
            if (!$in) {
                $fail(0, __('file not readable', 'azurecost'));
            }
            $first = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($in, self::MAX_LINE));
            $sep = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
            $header = str_getcsv(rtrim($first, "\r\n"), $sep, '"', '');
            $col = array_flip(array_map(static fn ($c) => strtolower(trim((string) $c)), $header));
            $missing = array_filter(self::REQUIRED, static fn ($c) => !isset($col[strtolower($c)]));
            if (!isset($col['providername']) && !isset($col['serviceprovidername'])) {
                $missing[] = 'ProviderName / ServiceProviderName';
            }
            if ($missing) {
                $fail(1, sprintf(__('not a FOCUS file, missing columns: %s', 'azurecost'), implode(', ', $missing)));
            }
            for ($line = 2; ($row = fgetcsv($in, self::MAX_LINE, $sep, '"', '')) !== false; $line++) {
                if (gztell($in) > self::MAX_BYTES) {
                    $fail($line, __('file not readable', 'azurecost'));
                }
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== count($header)) {
                    $fail($line, __('wrong number of columns', 'azurecost'));
                }
                $get = static fn (string $name): string => isset($col[$name]) ? trim((string) $row[$col[$name]]) : '';

                $provider = self::provider($get('providername') ?: $get('serviceprovidername'));
                if ($provider === '') {
                    $fail($line, __('empty provider', 'azurecost'));
                }
                if ($provider === 'azure') {
                    $fail($line, __('Azure costs come from the API collection; importing them would count them twice.', 'azurecost'));
                }
                $day = substr($get('chargeperiodstart'), 0, 10);
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
                if (!$date || $date->format('Y-m-d') !== $day) {
                    $fail($line, __('invalid ChargePeriodStart', 'azurecost'));
                }
                $billed = $get('billedcost');
                $effective = $get('effectivecost');
                if (!is_numeric($billed) || ($effective !== '' && !is_numeric($effective))) {
                    $fail($line, __('invalid cost', 'azurecost'));
                }
                $currency = strtoupper($get('billingcurrency'));
                if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                    $fail($line, __('invalid BillingCurrency', 'azurecost'));
                }
                $billed = (float) $billed;
                $month = substr($day, 0, 7) . '-01';
                $account = $get('subaccountid') ?: $get('billingaccountid') ?: '-';
                $name = $cut($get('subaccountname') ?: $get('subaccountid') ?: $get('billingaccountname') ?: $account);
                $scope = $cut("focus/{$provider}/{$account}");
                $service = $cut($get('servicename') ?: '-');
                $replace[$scope][$month] = true;

                $add($costs, $uid($day, $scope, $name, $service, $currency), [$day, $scope, $name, $service, '-', $currency, $provider], $billed);
                if (isset($col['effectivecost'])) {
                    $add($amortized, $uid($month, $scope, $service, $currency), [$month, $scope, $name, $service, $currency, $provider], (float) $effective);
                }
                $row_tags = [];
                if (isset($col['tags'])) {
                    $row_tags = self::tags($get('tags'));
                    if ($row_tags === null) {
                        $fail($line, __('Tags is not a JSON object', 'azurecost'));
                    }
                    foreach ($row_tags as $key => $value) {
                        $value = $value === '' ? '(empty)' : $value;
                        $add($tags, $uid($month, $scope, (string) $key, $value, $currency), [$month, $scope, $name, (string) $key, $value, $currency, $provider], $billed);
                    }
                }
                // lowercase like the collector does, so that links to assets match
                $resource = mb_strtolower($get('resourceid'));
                if ($resource !== '') {
                    $add($resources, $uid($month, $scope, $resource, $currency), [$month, $scope, $name, $resource, $service, '-', $currency, $provider], $billed);
                    // the tags of the most recent charge of the resource win
                    if (isset($col['tags']) && $day >= ($inventory[$uid($scope, $resource)][0] ?? '')) {
                        $inventory[$uid($scope, $resource)] = [$day, $scope, $name, $resource,
                            (string) json_encode((object) $row_tags, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
                    }
                }

                $s = &$summary[$provider];
                $s ??= ['rows' => 0, 'accounts' => [], 'from' => $day, 'to' => $day, 'totals' => []];
                $s['rows']++;
                $s['accounts'][$account] = true;
                $s['from'] = min($s['from'], $day);
                $s['to'] = max($s['to'], $day);
                $s['totals'][$currency] = ($s['totals'][$currency] ?? 0) + $billed;
                unset($s);
                $lines++;
            }
            gzclose($in);
        }
        if (!$lines) {
            throw new InvalidArgumentException(__('The file has no cost rows.', 'azurecost'));
        }

        if ($dryRun) {
            // what the import would replace
            foreach ($replace as $scope => $months) {
                $provider = explode('/', $scope)[1] ?? '';
                foreach (array_keys($months) as $month) {
                    $next = (new DateTimeImmutable($month))->modify('+1 month')->format('Y-m-d');
                    $summary[$provider]['replaces'] = ($summary[$provider]['replaces'] ?? 0) + countElementsInTable(Db::COSTS, [
                        'scope' => $scope, ['day' => ['>=', $month]], ['day' => ['<', $next]],
                    ]);
                }
            }
            return self::accounts($summary);
        }

        Db::atomic(static function () use ($costs, $resources, $tags, $amortized, $inventory, $replace, $lines): void {
            // demonstration data never mixes with real data
            Demo::clear();
            foreach ($replace as $scope => $months) {
                foreach (array_keys($months) as $month) {
                    $next = (new DateTimeImmutable($month))->modify('+1 month')->format('Y-m-d');
                    Db::delete(Db::COSTS, ['scope' => $scope, ['day' => ['>=', $month]], ['day' => ['<', $next]]]);
                    foreach ([Db::RESOURCES, Db::TAGS, Db::AMORTIZED] as $table) {
                        Db::delete($table, ['scope' => $scope, 'month' => $month]);
                    }
                }
            }
            $with_uid = static fn (array $set): array => array_map(static fn ($k, $v) => [$k, ...$v], array_keys($set), $set);
            Db::insertMany(Db::COSTS, ['uid', 'day', 'scope', 'subscription', 'service', 'resource_group', 'currency', 'provider', 'amount'], $with_uid($costs));
            Db::insertMany(Db::RESOURCES, ['uid', 'month', 'scope', 'subscription', 'resource', 'service', 'resource_group', 'currency', 'provider', 'amount'], $with_uid($resources));
            Db::insertMany(Db::TAGS, ['uid', 'month', 'scope', 'subscription', 'tag_key', 'tag_value', 'currency', 'provider', 'amount'], $with_uid($tags));
            Db::insertMany(Db::AMORTIZED, ['uid', 'month', 'scope', 'subscription', 'service', 'currency', 'provider', 'amount'], $with_uid($amortized));
            foreach (array_chunk(array_keys($inventory), 400) as $chunk) {
                Db::delete(Db::INVENTORY, ['uid' => $chunk]);
            }
            Db::insertMany(Db::INVENTORY, ['uid', 'scope', 'subscription', 'resource', 'tags'], array_map(
                static fn ($k, $v) => [$k, $v[1], $v[2], $v[3], $v[4]],
                array_keys($inventory),
                $inventory
            ));
            $now = gmdate('Y-m-d H:i:s');
            Db::insertMany(Db::COLLECTIONS, ['date_start', 'date_end', 'mode', 'status', 'row_count'], [[$now, $now, 'focus', 'imported', $lines]]);
        });

        return self::accounts($summary);
    }

    private static function accounts(array $summary): array
    {
        foreach ($summary as &$s) {
            $s['accounts'] = count($s['accounts']);
        }
        unset($s);
        return $summary;
    }

    /** Name and real type of the file: a CSV, plain or compressed, and nothing else. */
    public static function checkFile(string $path, string $label): void
    {
        $mime = is_file($path) ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path) : '';
        $allowed = ['text/plain', 'text/csv', 'application/csv', 'application/gzip', 'application/x-gzip'];
        if (!preg_match('/\.(csv|txt|gz)$/i', $label) || ($mime !== '' && !in_array($mime, $allowed, true))) {
            throw new InvalidArgumentException(sprintf(__('%1$s: not a CSV file (type %2$s)', 'azurecost'), $label, $mime ?: '?'));
        }
    }

    /** One line per provider, to compare the totals with the invoice. */
    public static function describe(array $summary): array
    {
        $out = [];
        foreach ($summary as $provider => $s) {
            $totals = [];
            foreach ($s['totals'] as $currency => $v) {
                $totals[] = $currency . ' ' . number_format($v, 2, '.', '');
            }
            $out[] = sprintf(
                __('%1$s: %2$d row(s), %3$d account(s), %4$s to %5$s, billed %6$s', 'azurecost'),
                self::providerName($provider),
                $s['rows'],
                $s['accounts'],
                $s['from'],
                $s['to'],
                implode(' + ', $totals)
            ) . (empty($s['replaces']) ? '' : ' ' . sprintf(__('Replaces %d existing cost row(s).', 'azurecost'), $s['replaces']));
        }
        return $out;
    }
}
