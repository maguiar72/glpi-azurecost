<?php

namespace GlpiPlugin\Azurecost;

use DBmysql;

/**
 * Thin SQL helper: positional "?" parameters are quoted by the GLPI connection.
 * The aggregations of this plugin (GROUP BY, date arithmetic) are simpler to read as SQL
 * than as GLPI criteria arrays; no SQL literal in this plugin contains a question mark.
 */
final class Db
{
    public const P = 'glpi_plugin_azurecost_';
    public const COSTS = self::P . 'costs';
    public const RESOURCES = self::P . 'resourcecosts';
    public const TAGS = self::P . 'tagcosts';
    public const AMORTIZED = self::P . 'amortizedcosts';
    public const RECOMMENDATIONS = self::P . 'recommendations';
    public const COLLECTIONS = self::P . 'collections';
    public const SUBSCRIPTIONS = self::P . 'subscriptions';
    public const SCOPE_STATUS = self::P . 'scopestatuses';
    public const EXTRA_STATUS = self::P . 'extrastatuses';
    public const BUDGETS = self::P . 'budgets';
    public const COMMITMENTS = self::P . 'commitments';
    public const ALERTS = self::P . 'alerts';
    public const INVENTORY = self::P . 'inventories';
    public const LINKS = self::P . 'links';

    /** Tables filled by the collector (replaced as a whole by an import). */
    public const COLLECTED = [
        self::COSTS, self::RESOURCES, self::TAGS, self::AMORTIZED, self::RECOMMENDATIONS,
        self::COLLECTIONS, self::SUBSCRIPTIONS, self::SCOPE_STATUS, self::EXTRA_STATUS, self::INVENTORY,
    ];
    public const ALL = [...self::COLLECTED, self::BUDGETS, self::COMMITMENTS, self::ALERTS, self::LINKS];

    /** DBmysql::quoteValue() turns the text "null" into NULL (GLPI 11 and 12): quote it as the text it is. */
    public static function quote(mixed $value): string
    {
        return $value === 'null' || $value === 'NULL' ? "'{$value}'" : (string) DBmysql::quoteValue($value);
    }

    public static function bind(string $sql, array $params): string
    {
        $parts = explode('?', $sql);
        if (count($parts) - 1 !== count($params)) {
            throw new \InvalidArgumentException('SQL parameter count mismatch');
        }
        $out = array_shift($parts);
        foreach (array_values($params) as $i => $value) {
            $out .= self::quote($value) . $parts[$i];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function rows(string $sql, array $params = []): array
    {
        global $DB;
        $res = $DB->doQuery(self::bind($sql, $params));
        $rows = [];
        if ($res instanceof \mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
            $res->free();
        }
        return $rows;
    }

    public static function row(string $sql, array $params = []): ?array
    {
        return self::rows($sql, $params)[0] ?? null;
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $row = self::row($sql, $params);
        return $row === null ? null : reset($row);
    }

    public static function exec(string $sql, array $params = []): void
    {
        global $DB;
        $DB->doQuery(self::bind($sql, $params));
    }

    /**
     * Runs $work inside a transaction. GLPI nests transactions with savepoints, so this is safe
     * inside a transaction opened by the caller (the self-test does that and rolls everything back).
     * @template T
     * @param callable():T $work
     * @return T
     */
    public static function atomic(callable $work): mixed
    {
        global $DB;
        $DB->beginTransaction();
        try {
            $result = $work();
            $DB->commit();
            return $result;
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
    }

    /** Multi-row insert in batches. $rows are lists in the order of $columns. */
    public static function insertMany(string $table, array $columns, array $rows, int $batch = 400): int
    {
        global $DB;
        $cols = implode(',', array_map(static fn ($c) => "`{$c}`", $columns));
        $n = 0;
        foreach (array_chunk($rows, $batch) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $values[] = '(' . implode(',', array_map([self::class, 'quote'], $row)) . ')';
            }
            $DB->doQuery("INSERT INTO `{$table}` ({$cols}) VALUES " . implode(',', $values));
            $n += count($chunk);
        }
        return $n;
    }
}
