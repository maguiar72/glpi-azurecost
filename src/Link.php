<?php

namespace GlpiPlugin\Azurecost;

use Appliance;
use CommonDBTM;
use Computer;
use DatabaseInstance;
use InvalidArgumentException;
use NetworkEquipment;

/** Link between an Azure resource (its resource ID) and a GLPI asset: one asset per resource. */
final class Link
{
    public const TYPES = [Computer::class, Appliance::class, NetworkEquipment::class, DatabaseInstance::class];

    public static function shortName(string $resource): string
    {
        // AWS ARNs may end in "type:name"
        if (str_starts_with($resource, 'arn:') && preg_match('~[^/:]+$~', $resource, $m)) {
            return $m[0];
        }
        $slash = strrpos($resource, '/');
        return $slash === false ? $resource : substr($resource, $slash + 1);
    }

    private static function uid(string $resource): string
    {
        return sha1(mb_strtolower($resource));
    }

    private static function asset(string $itemtype, int $items_id): ?CommonDBTM
    {
        if (!in_array($itemtype, self::TYPES, true) || $items_id <= 0) {
            return null;
        }
        $item = new $itemtype();
        return $item->getFromDB($items_id) ? $item : null;
    }

    /** Links (or moves the link of) a resource; the user must be allowed to update the asset(s). */
    public static function set(string $resource, string $itemtype, int $items_id): void
    {
        $resource = mb_strtolower(trim($resource));
        $item = self::asset($itemtype, $items_id);
        if ($item === null || !$item->can($items_id, UPDATE)) {
            throw new InvalidArgumentException(__('Asset not found or not allowed.', 'azurecost'));
        }
        if ($resource === '' || !Db::value('SELECT 1 FROM `' . Db::RESOURCES . '` WHERE `resource` = ? LIMIT 1', [$resource])) {
            throw new InvalidArgumentException(__('Unknown resource.', 'azurecost'));
        }
        self::remove($resource);
        Db::exec(
            'INSERT INTO `' . Db::LINKS . '` (`uid`, `resource`, `itemtype`, `items_id`, `users_id`, `date_creation`) VALUES (?, ?, ?, ?, ?, ?)',
            [self::uid($resource), $resource, $itemtype, $items_id, (int) \Session::getLoginUserID(), date('Y-m-d H:i:s')]
        );
    }

    /** Removes the link of a resource. A link to an asset that no longer exists can always be removed. */
    public static function remove(string $resource): void
    {
        $link = Db::row('SELECT `itemtype`, `items_id` FROM `' . Db::LINKS . '` WHERE `uid` = ?', [self::uid($resource)]);
        if ($link === null) {
            return;
        }
        $item = self::asset($link['itemtype'], (int) $link['items_id']);
        if ($item !== null && !$item->can((int) $link['items_id'], UPDATE)) {
            throw new InvalidArgumentException(__('Asset not found or not allowed.', 'azurecost'));
        }
        Db::exec('DELETE FROM `' . Db::LINKS . '` WHERE `uid` = ?', [self::uid($resource)]);
    }

    /**
     * Linked asset of each resource, as the current user may see it.
     * @return array<string, array{linked: bool, name: ?string, url: ?string}> keyed by resource ID
     */
    public static function map(): array
    {
        $out = [];
        foreach (Db::rows('SELECT `resource`, `itemtype`, `items_id` FROM `' . Db::LINKS . '`') as $l) {
            $item = self::asset($l['itemtype'], (int) $l['items_id']);
            if ($item === null) {
                continue;
            }
            $visible = $item->can((int) $l['items_id'], READ);
            $out[$l['resource']] = [
                'linked' => true,
                'name' => $visible ? (string) $item->fields['name'] : null,
                'url' => $visible ? $item->getLinkURL() : null,
            ];
        }
        return $out;
    }

    /**
     * Assets whose name is the short name of a resource; a name matching two or more assets suggests nothing.
     * @param list<string> $names short names of resources
     * @return array<string, array{itemtype: string, items_id: int, name: string}> keyed by lower-case name
     */
    public static function suggestions(array $names): array
    {
        global $DB;

        $names = array_values(array_unique(array_filter($names)));
        if (!$names) {
            return [];
        }
        $found = [];
        foreach (self::TYPES as $type) {
            if (!$type::canView()) {
                continue;
            }
            $table = $type::getTable();
            $where = ['name' => $names, 'is_deleted' => 0] + getEntitiesRestrictCriteria($table, '', '', 'auto');
            if ($DB->fieldExists($table, 'is_template')) {
                $where['is_template'] = 0;
            }
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $table, 'WHERE' => $where]) as $row) {
                $found[mb_strtolower($row['name'])][] = ['itemtype' => $type, 'items_id' => (int) $row['id'], 'name' => $row['name']];
            }
        }
        return array_map(static fn ($m) => $m[0], array_filter($found, static fn ($m) => count($m) === 1));
    }
}
