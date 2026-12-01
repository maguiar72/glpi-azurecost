<?php

namespace GlpiPlugin\Azurecost;

use RuntimeException;
use SQLite3;

/**
 * Imports the SQLite database of the stand-alone "azure-consumo" collector (the Python
 * application this plugin replaces). Collected data is replaced as a whole, inside a
 * transaction, so the import can be repeated while the old collector is still running.
 * Budgets and commitments are imported only when the plugin has none (or when forced).
 */
final class Importer
{
    private const STATUS = ['ok' => 'ok', 'parcial' => 'partial', 'erro' => 'error', 'executando' => 'running'];

    /** @return array<string,int> rows written per table */
    public static function fromSqlite(string $path, bool $with_settings = false): array
    {
        global $DB;

        if (!extension_loaded('sqlite3')) {
            throw new RuntimeException('The PHP extension sqlite3 is required for the import.');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("File not readable: {$path}");
        }
        $src = new SQLite3($path, SQLITE3_OPEN_READONLY);
        $src->enableExceptions(true);
        $has = static fn (string $table): bool => (bool) $src->querySingle(
            "SELECT 1 FROM sqlite_master WHERE type='table' AND name='" . SQLite3::escapeString($table) . "'"
        );
        if (!$has('custo')) {
            throw new RuntimeException('Not an azure-consumo database (table "custo" not found).');
        }
        $read = static function (string $sql) use ($src): \Generator {
            $res = $src->query($sql);
            while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
                yield $row;
            }
        };
        $uid = static fn (...$parts): string => sha1(implode('|', $parts));
        $dt = static fn (?string $v): ?string => $v ? str_replace('T', ' ', substr($v, 0, 19)) : null;
        $done = [];

        $DB->beginTransaction();
        try {
            // imported FOCUS files (scope "focus/...") are kept
            $scoped = [Db::COSTS, Db::RESOURCES, Db::TAGS, Db::AMORTIZED, Db::INVENTORY];
            foreach (Db::COLLECTED as $table) {
                $DB->doQuery("DELETE FROM `{$table}`" . (in_array($table, $scoped, true) ? " WHERE `scope` NOT LIKE 'focus/%'" : ''));
            }

            $rows = [];
            foreach ($read('SELECT dia, escopo, assinatura, servico, grupo, moeda, valor FROM custo') as $r) {
                $rows[] = [$uid($r['dia'], $r['escopo'], $r['assinatura'], $r['servico'], $r['grupo'], $r['moeda']),
                    $r['dia'], $r['escopo'], $r['assinatura'], $r['servico'], $r['grupo'], $r['moeda'], $r['valor']];
            }
            $done[Db::COSTS] = Db::insertMany(Db::COSTS, ['uid', 'day', 'scope', 'subscription', 'service', 'resource_group', 'currency', 'amount'], $rows);

            if ($has('custo_recurso')) {
                $rows = [];
                foreach ($read('SELECT mes, escopo, assinatura, recurso, servico, grupo, moeda, valor FROM custo_recurso') as $r) {
                    $rows[] = [$uid($r['mes'], $r['escopo'], $r['recurso'], $r['moeda']), substr($r['mes'], 0, 10), $r['escopo'],
                        $r['assinatura'], $r['recurso'], $r['servico'], $r['grupo'], $r['moeda'], $r['valor']];
                }
                $done[Db::RESOURCES] = Db::insertMany(Db::RESOURCES, ['uid', 'month', 'scope', 'subscription', 'resource', 'service', 'resource_group', 'currency', 'amount'], $rows);
            }
            if ($has('custo_tag')) {
                $rows = [];
                foreach ($read('SELECT mes, escopo, assinatura, chave, valor_tag, moeda, valor FROM custo_tag') as $r) {
                    $rows[] = [$uid($r['mes'], $r['escopo'], $r['chave'], $r['valor_tag'], $r['moeda']), substr($r['mes'], 0, 10),
                        $r['escopo'], $r['assinatura'], $r['chave'], $r['valor_tag'], $r['moeda'], $r['valor']];
                }
                $done[Db::TAGS] = Db::insertMany(Db::TAGS, ['uid', 'month', 'scope', 'subscription', 'tag_key', 'tag_value', 'currency', 'amount'], $rows);
            }
            if ($has('custo_amortizado')) {
                $rows = [];
                foreach ($read('SELECT mes, escopo, assinatura, servico, moeda, valor FROM custo_amortizado') as $r) {
                    $rows[] = [$uid($r['mes'], $r['escopo'], $r['servico'], $r['moeda']), substr($r['mes'], 0, 10), $r['escopo'],
                        $r['assinatura'], $r['servico'], $r['moeda'], $r['valor']];
                }
                $done[Db::AMORTIZED] = Db::insertMany(Db::AMORTIZED, ['uid', 'month', 'scope', 'subscription', 'service', 'currency', 'amount'], $rows);
            }
            if ($has('advisor')) {
                $rows = [];
                foreach ($read('SELECT * FROM advisor') as $r) {
                    $rows[] = [$uid($r['id'], $r['escopo']), mb_substr((string) $r['id'], 0, 255), $r['escopo'], $r['assinatura'], $r['tipo'],
                        $r['sku'], $r['impacto'], $r['problema'], $r['recurso'], $r['prazo'], $r['qtd'],
                        (float) $r['economia_anual'], (float) $r['economia_mensal'], $r['moeda'] ?: 'USD'];
                }
                $done[Db::RECOMMENDATIONS] = Db::insertMany(Db::RECOMMENDATIONS, ['uid', 'recommendation', 'scope', 'subscription', 'type', 'sku',
                    'impact', 'problem', 'resource', 'term', 'quantity', 'annual_savings', 'monthly_savings', 'currency'], $rows);
            }
            if ($has('coletas')) {
                $rows = [];
                foreach ($read('SELECT * FROM coletas ORDER BY id') as $r) {
                    $rows[] = [(int) $r['id'], $dt($r['inicio']), $dt($r['fim']), $r['modo'],
                        self::STATUS[$r['status']] ?? $r['status'], $r['linhas'], $r['erro']];
                }
                $done[Db::COLLECTIONS] = Db::insertMany(Db::COLLECTIONS, ['id', 'date_start', 'date_end', 'mode', 'status', 'row_count', 'error'], $rows);
            }
            if ($has('assinaturas')) {
                $rows = [];
                foreach ($read('SELECT id, nome FROM assinaturas') as $r) {
                    $rows[] = [$r['id'], $r['nome']];
                }
                $done[Db::SUBSCRIPTIONS] = Db::insertMany(Db::SUBSCRIPTIONS, ['subscription_id', 'name'], $rows);
            }
            if ($has('escopo_status')) {
                $rows = [];
                foreach ($read('SELECT * FROM escopo_status') as $r) {
                    $rows[] = [$r['escopo'], $dt($r['ultimo_ok']), $dt($r['ultimo_erro']), $r['erro'], $r['linhas']];
                }
                $done[Db::SCOPE_STATUS] = Db::insertMany(Db::SCOPE_STATUS, ['scope', 'last_ok', 'last_error', 'error', 'row_count'], $rows);
            }
            if ($has('extras_status')) {
                $kinds = ['recursos' => 'resources', 'tags' => 'tags', 'amortizado' => 'amortized', 'advisor' => 'advisor'];
                $rows = [];
                foreach ($read('SELECT * FROM extras_status') as $r) {
                    $rows[] = [$r['escopo'], $kinds[$r['tipo']] ?? $r['tipo'], $dt($r['ultimo_ok']), $r['erro']];
                }
                $done[Db::EXTRA_STATUS] = Db::insertMany(Db::EXTRA_STATUS, ['scope', 'kind', 'last_ok', 'error'], $rows);
            }

            // Settings edited by people: never overwritten silently.
            if ($has('orcamento') && ($with_settings || !countElementsInTable(Db::BUDGETS))) {
                $DB->doQuery('DELETE FROM `' . Db::BUDGETS . '`');
                $rows = [];
                foreach ($read('SELECT assinatura, valor FROM orcamento') as $r) {
                    $rows[] = [$r['assinatura'], $r['valor']];
                }
                $done[Db::BUDGETS] = Db::insertMany(Db::BUDGETS, ['subscription', 'amount'], $rows);
            }
            if ($has('contrato') && ($with_settings || !countElementsInTable(Db::COMMITMENTS))) {
                $DB->doQuery('DELETE FROM `' . Db::COMMITMENTS . '`');
                $rows = [];
                foreach ($read('SELECT * FROM contrato') as $r) {
                    $rows[] = [mb_substr((string) $r['nome'], 0, 255), $r['valor'], $r['inicio'] ?: null, ($r['fim'] ?? null) ?: null];
                }
                $done[Db::COMMITMENTS] = Db::insertMany(Db::COMMITMENTS, ['name', 'amount', 'date_start', 'date_end'], $rows);
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        } finally {
            $src->close();
        }
        return $done;
    }
}
