<?php

namespace GlpiPlugin\Azurecost;

use DBmysql;
use Glpi\DBAL\QueryExpression;

/**
 * Data access of the plugin, over the query builder of GLPI ($DB->request(), insert(), update(), delete()).
 * No SQL text is written outside the installation (src/Install.php).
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
    public const ENTITIES = self::P . 'entities';
    public const INVENTORY = self::P . 'inventories';
    public const LINKS = self::P . 'links';

    /** Tables filled by the collector (replaced as a whole by an import). */
    public const COLLECTED = [
        self::COSTS, self::RESOURCES, self::TAGS, self::AMORTIZED, self::RECOMMENDATIONS,
        self::COLLECTIONS, self::SUBSCRIPTIONS, self::SCOPE_STATUS, self::EXTRA_STATUS, self::INVENTORY,
    ];
    public const ALL = [...self::COLLECTED, self::BUDGETS, self::COMMITMENTS, self::ALERTS, self::LINKS, self::ENTITIES];

    /** DBmysql::quoteValue() turns the text "null" into NULL (GLPI 11 and 12): quote it as the text it is. */
    public static function quote(mixed $value): string
    {
        return $value === 'null' || $value === 'NULL' ? "'{$value}'" : (string) DBmysql::quoteValue($value);
    }

    // ---------------------------------------------------------------- expressions
    /** An SQL expression written by the plugin (never built from user input). */
    public static function expr(string $sql): QueryExpression
    {
        return new QueryExpression($sql);
    }

    /** `column` AS `alias` */
    public static function col(string $column, string $alias): QueryExpression
    {
        return self::expr(DBmysql::quoteName($column) . ' AS ' . DBmysql::quoteName($alias));
    }

    /** SUM(`column`) AS `alias`, also MAX, MIN and COUNT */
    public static function agg(string $function, string $column, string $alias): QueryExpression
    {
        if (!in_array($function, ['SUM', 'MAX', 'MIN', 'COUNT'], true)) {
            throw new \InvalidArgumentException('aggregate function');
        }
        return self::expr($function . '(' . DBmysql::quoteName($column) . ') AS ' . DBmysql::quoteName($alias));
    }

    /** Month of a date column as YYYY-MM. */
    public static function month(string $column, string $alias): QueryExpression
    {
        return self::expr("DATE_FORMAT(" . DBmysql::quoteName($column) . ", '%Y-%m') AS " . DBmysql::quoteName($alias));
    }

    /** The text "null" is data here: the iterator and quoteValue() would turn it into SQL NULL. */
    public static function lit(mixed $value): mixed
    {
        return $value === 'null' || $value === 'NULL' ? self::expr("'{$value}'") : $value;
    }

    /** `column` LIKE '%term%', the characters of $term being taken literally. */
    public static function like(string $column, string $term): QueryExpression
    {
        global $DB;
        return self::expr(
            DBmysql::quoteName($column) . ' LIKE ' . $DB->quote('%' . str_replace(['|', '%', '_'], ['||', '|%', '|_'], $term) . '%') . " ESCAPE '|'"
        );
    }

    /** `column` BETWEEN $from AND $to, as two entries to merge into a WHERE list. */
    public static function between(string $column, string $from, string $to): array
    {
        return [[$column => ['>=', $from]], [$column => ['<=', $to]]];
    }

    // ---------------------------------------------------------------- reading
    /**
     * Rows as the driver of GLPI returns them (integers and floats native, decimals as text).
     * @param list<string|QueryExpression> $fields empty = every column
     * @param array<mixed> $where criteria of $DB->request()
     * @param array<string,mixed> $options GROUPBY, ORDER, LIMIT
     * @return list<array<string,?string>>
     */
    public static function select(string $table, array $fields = [], array $where = [], array $options = []): array
    {
        global $DB;

        $criteria = ['FROM' => $table] + ($fields ? ['SELECT' => $fields] : []) + ($where ? ['WHERE' => $where] : []) + $options;
        return iterator_to_array($DB->request($criteria), false);
    }

    public static function row(string $table, array $fields = [], array $where = [], array $options = []): ?array
    {
        return self::select($table, $fields, $where, ['LIMIT' => 1] + $options)[0] ?? null;
    }

    /** First column of the first row. */
    public static function value(string $table, string|QueryExpression $field, array $where = [], array $options = []): mixed
    {
        $row = self::row($table, [$field], $where, $options);
        return $row === null ? null : reset($row);
    }

    public static function count(string $table, array $where = []): int
    {
        return (int) countElementsInTable($table, $where);
    }

    public static function exists(string $table, array $where = []): bool
    {
        return self::row($table, [self::expr('1 AS ' . DBmysql::quoteName('one'))], $where) !== null;
    }

    // ---------------------------------------------------------------- writing
    /** @return int id of the new row */
    public static function insert(string $table, array $row): int
    {
        global $DB;
        $DB->insert($table, array_map([self::class, 'lit'], $row));
        return (int) $DB->insertId();
    }

    public static function update(string $table, array $set, array $where): void
    {
        global $DB;
        $DB->update($table, array_map([self::class, 'lit'], $set), $where);
    }

    /** Updates the row that matches $where, or inserts $set together with $where. */
    public static function upsert(string $table, array $set, array $where): void
    {
        global $DB;
        $DB->updateOrInsert($table, array_map([self::class, 'lit'], $set), array_map([self::class, 'lit'], $where));
    }

    public static function delete(string $table, array $where): void
    {
        global $DB;
        $DB->delete($table, $where);
    }

    /** Empties a table (every table of the plugin has an `id`). */
    public static function clear(string $table, array $where = []): void
    {
        self::delete($table, $where ?: ['id' => ['>', 0]]);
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

    /** Rows are lists in the order of $columns; one INSERT each (the same on GLPI 11 and 12). */
    public static function insertMany(string $table, array $columns, array $rows): int
    {
        foreach ($rows as $row) {
            self::insert($table, array_combine($columns, $row));
        }
        return count($rows);
    }
}
