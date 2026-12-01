<?php

namespace GlpiPlugin\Azurecost;

use InvalidArgumentException;
use Session;

/**
 * Costs by GLPI entity. Each subscription (or imported account) can be assigned to an entity, with or
 * without its child entities; what is not assigned belongs to the root entity, recursively, which every
 * user sees (nothing changes until someone assigns an entity). A user sees the costs of the scopes whose
 * entity is among the entities of the session, by the same rule as any GLPI item.
 *
 * Budgets, commitments and the collection log are global to the plugin: they are shown only to who sees
 * every scope.
 */
final class Entities
{
    /** Scopes the current user may not see. The automatic actions and the console have no user and see everything. */
    public static function hidden(): array
    {
        if (!Session::getLoginUserID()) {
            return [];
        }
        $mapped = array_column(Db::select(Db::ENTITIES, ['scope']), 'scope');
        if (!$mapped) {
            return [];
        }
        $visible = array_column(Db::select(Db::ENTITIES, ['scope'], getEntitiesRestrictCriteria(Db::ENTITIES, 'entities_id', '', true)), 'scope');
        return array_values(array_diff($mapped, $visible));
    }

    /** True when some scope is hidden from the current user. */
    public static function restricted(): bool
    {
        return self::hidden() !== [];
    }

    /** WHERE entry that leaves the hidden scopes out (nothing when there are none). */
    public static function criteria(): array
    {
        $hidden = self::hidden();
        return $hidden ? ['NOT' => ['scope' => $hidden]] : [];
    }

    /** Refuses what only a user who sees every scope may do (budget total, commitments). */
    public static function requireFullAccess(): void
    {
        if (self::restricted()) {
            throw new InvalidArgumentException(__('Not allowed for a user who sees only some entities.', 'azurecost'));
        }
    }

    /**
     * Subscriptions and accounts the user sees, with their entity.
     * @return list<array{scope:string,name:string,provider:string,entities_id:int,is_recursive:int}>
     */
    public static function rows(): array
    {
        $mapping = array_column(Db::select(Db::ENTITIES), null, 'scope');
        $rows = [];
        foreach (Db::select(Db::COSTS, ['scope', Db::agg('MAX', 'subscription', 'name'), Db::agg('MAX', 'provider', 'provider')], self::criteria(), ['GROUPBY' => ['scope'], 'ORDER' => ['name']]) as $r) {
            $m = $mapping[$r['scope']] ?? null;
            $rows[] = [
                'scope' => $r['scope'], 'name' => $r['name'], 'provider' => Focus::providerName($r['provider']),
                'entities_id' => (int) ($m['entities_id'] ?? 0), 'is_recursive' => (int) ($m['is_recursive'] ?? 1),
            ];
        }
        return $rows;
    }

    /** Saves the assignments posted by the settings form: scope[], entities_id[], is_recursive[] (same index). */
    public static function save(array $input): int
    {
        $known = array_column(self::rows(), 'scope');
        $saved = 0;
        foreach ((array) ($input['scope'] ?? []) as $i => $scope) {
            $entity = (int) ($input['entities_id'][$i] ?? 0);
            $recursive = empty($input['is_recursive'][$i]) ? 0 : 1;
            if (!is_string($scope) || !in_array($scope, $known, true) || !Session::haveAccessToEntity($entity)) {
                continue;
            }
            if ($entity === 0 && $recursive === 1) {
                Db::delete(Db::ENTITIES, ['scope' => $scope]);   // the default
            } else {
                Db::upsert(Db::ENTITIES, ['entities_id' => $entity, 'is_recursive' => $recursive, 'date_mod' => date('Y-m-d H:i:s')], ['scope' => $scope]);
            }
            $saved++;
        }
        return $saved;
    }
}
