<?php

namespace GlpiPlugin\Azurecost;

use CronTask;
use DBConnection;
use Plugin;
use Profile;
use ProfileRight;

final class Install
{
    public static function install(): bool
    {
        self::createTables();

        // 0.4.0: the single UTC hour became a schedule (days and hours in the GLPI time zone)
        $old = \Config::getConfigurationValues(Config::CONTEXT, ['collect_hour', 'collect_hours']);
        if (isset($old['collect_hour']) && $old['collect_hour'] !== '' && !isset($old['collect_hours'])) {
            $local = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->setTime((int) $old['collect_hour'], 0)->setTimezone(Collector::timezone());
            \Config::setConfigurationValues(Config::CONTEXT, ['collect_hours' => (string) (int) $local->format('G')]);
        }
        \Config::deleteConfigurationValues(Config::CONTEXT, ['collect_hour']);

        $missing = array_diff_key(Config::defaults(), \Config::getConfigurationValues(Config::CONTEXT));
        if ($missing) {
            \Config::setConfigurationValues(Config::CONTEXT, $missing);
        }

        self::installRights();
        self::installProfiles();

        self::installNotification();

        // Enabled from the start, but it does nothing until the Azure credentials are set.
        CronTask::register(Collector::class, 'Collect', 5 * MINUTE_TIMESTAMP, [
            'comment' => 'Azure Cost: collects cost data from Azure, a few steps per execution',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]);
        return true;
    }

    public static function uninstall(): bool
    {
        global $DB;

        // Profiles created by the plugin are removed only when nobody uses them.
        $ids = \Config::getConfigurationValues(Config::CONTEXT, ['profile_viewer_id', 'profile_admin_id']);
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && !countElementsInTable('glpi_profiles_users', ['profiles_id' => $id])) {
                (new Profile())->delete(['id' => $id], true);
            }
        }

        foreach (Db::ALL as $table) {
            $DB->doQuery("DROP TABLE IF EXISTS `{$table}`");
        }
        self::uninstallNotification();
        ProfileRight::deleteProfileRights([Cost::$rightname, Config::RIGHT]);
        CronTask::unregister('azurecost');
        \Config::deleteConfigurationValues(Config::CONTEXT, array_keys(Config::defaults()));
        Version::forget();
        return true;
    }

    private static function createTables(): void
    {
        global $DB;

        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign      = DBConnection::getDefaultPrimaryKeySignOption();
        $end       = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";
        $id        = "`id` int {$sign} NOT NULL AUTO_INCREMENT";
        // `uid` = sha1 of the natural key (too long for an index on utf8mb4 columns).
        $uid       = "`uid` char(40) NOT NULL";
        $money     = "decimal(24,8) NOT NULL DEFAULT '0'";

        $tables = [
            Db::COSTS => "{$id}, {$uid},
                `day` date NOT NULL,
                `scope` varchar(255) NOT NULL,
                `subscription` varchar(255) NOT NULL,
                `service` varchar(255) NOT NULL,
                `resource_group` varchar(255) NOT NULL,
                `currency` varchar(10) NOT NULL,
                `amount` {$money},
                PRIMARY KEY (`id`), UNIQUE KEY `uid` (`uid`), KEY `day` (`day`), KEY `currency_day` (`currency`,`day`)",
            Db::RESOURCES => "{$id}, {$uid},
                `month` date NOT NULL,
                `scope` varchar(255) NOT NULL,
                `subscription` varchar(255) NOT NULL,
                `resource` text NOT NULL,
                `service` varchar(255) NOT NULL,
                `resource_group` varchar(255) NOT NULL,
                `currency` varchar(10) NOT NULL,
                `amount` {$money},
                PRIMARY KEY (`id`), UNIQUE KEY `uid` (`uid`), KEY `month` (`month`)",
            Db::TAGS => "{$id}, {$uid},
                `month` date NOT NULL,
                `scope` varchar(255) NOT NULL,
                `subscription` varchar(255) NOT NULL,
                `tag_key` varchar(255) NOT NULL,
                `tag_value` text NOT NULL,
                `currency` varchar(10) NOT NULL,
                `amount` {$money},
                PRIMARY KEY (`id`), UNIQUE KEY `uid` (`uid`), KEY `month` (`month`)",
            Db::AMORTIZED => "{$id}, {$uid},
                `month` date NOT NULL,
                `scope` varchar(255) NOT NULL,
                `subscription` varchar(255) NOT NULL,
                `service` varchar(255) NOT NULL,
                `currency` varchar(10) NOT NULL,
                `amount` {$money},
                PRIMARY KEY (`id`), UNIQUE KEY `uid` (`uid`), KEY `month` (`month`)",
            Db::RECOMMENDATIONS => "{$id}, {$uid},
                `recommendation` varchar(255) NOT NULL,
                `scope` varchar(255) NOT NULL,
                `subscription` varchar(255) NOT NULL,
                `type` varchar(255) DEFAULT NULL,
                `sku` varchar(255) DEFAULT NULL,
                `impact` varchar(50) DEFAULT NULL,
                `problem` text,
                `resource` text,
                `term` varchar(50) DEFAULT NULL,
                `quantity` varchar(50) DEFAULT NULL,
                `annual_savings` {$money},
                `monthly_savings` {$money},
                `currency` varchar(10) NOT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `uid` (`uid`)",
            Db::COLLECTIONS => "{$id},
                `date_start` timestamp NULL DEFAULT NULL,
                `date_end` timestamp NULL DEFAULT NULL,
                `mode` varchar(20) DEFAULT NULL,
                `status` varchar(20) DEFAULT NULL,
                `row_count` int DEFAULT NULL,
                `error` text,
                PRIMARY KEY (`id`)",
            Db::SUBSCRIPTIONS => "{$id},
                `subscription_id` varchar(64) NOT NULL,
                `name` varchar(255) NOT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `subscription_id` (`subscription_id`)",
            Db::SCOPE_STATUS => "{$id},
                `scope` varchar(255) NOT NULL,
                `last_ok` timestamp NULL DEFAULT NULL,
                `last_error` timestamp NULL DEFAULT NULL,
                `error` text,
                `row_count` int DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `scope` (`scope`)",
            Db::EXTRA_STATUS => "{$id},
                `scope` varchar(255) NOT NULL,
                `kind` varchar(30) NOT NULL,
                `last_ok` timestamp NULL DEFAULT NULL,
                `error` text,
                PRIMARY KEY (`id`), UNIQUE KEY `scope_kind` (`scope`,`kind`)",
            // 0.5.0: tags of each resource (collected) and its link to a GLPI asset (kept across collections)
            Db::INVENTORY => "{$id}, {$uid},
                `scope` varchar(255) NOT NULL,
                `subscription` varchar(255) NOT NULL,
                `resource` text NOT NULL,
                `tags` text,
                PRIMARY KEY (`id`), UNIQUE KEY `uid` (`uid`), KEY `scope` (`scope`)",
            Db::LINKS => "{$id}, {$uid},
                `resource` text NOT NULL,
                `itemtype` varchar(100) NOT NULL,
                `items_id` int {$sign} NOT NULL DEFAULT '0',
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `uid` (`uid`), KEY `item` (`itemtype`,`items_id`)",
            // 0.7.0: entity of each subscription or account (kept across collections and imports)
            Db::ENTITIES => "{$id},
                `scope` varchar(255) NOT NULL,
                `entities_id` int {$sign} NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '1',
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `scope` (`scope`), KEY `entities_id` (`entities_id`)",
            Db::BUDGETS => "{$id},
                `subscription` varchar(255) NOT NULL,
                `amount` decimal(20,2) NOT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `subscription` (`subscription`)",
            Db::COMMITMENTS => "{$id},
                `name` varchar(255) NOT NULL,
                `amount` decimal(20,2) NOT NULL,
                `date_start` date DEFAULT NULL,
                `date_end` date DEFAULT NULL,
                `contracts_id` int {$sign} NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`), KEY `contracts_id` (`contracts_id`)",
            Db::ALERTS => "{$id},
                `name` varchar(255) NOT NULL,
                `kind` varchar(40) NOT NULL,
                `subject` varchar(255) NOT NULL,
                `message` text,
                `entities_id` int {$sign} NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '1',
                `is_active` tinyint NOT NULL DEFAULT '1',
                `date_notified` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `active` (`is_active`,`kind`), KEY `entities_id` (`entities_id`)",
        ];
        foreach ($tables as $table => $definition) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `{$table}` ({$definition}) {$end}");
            }
        }
        // 0.6.0: cloud of each cost row; what the Azure collector writes takes the default
        foreach ([Db::COSTS, Db::RESOURCES, Db::TAGS, Db::AMORTIZED] as $table) {
            if (!$DB->fieldExists($table, 'provider')) {
                $DB->doQuery("ALTER TABLE `{$table}` ADD COLUMN `provider` varchar(40) NOT NULL DEFAULT 'azure', ADD KEY `provider` (`provider`)");
            }
        }
        // 0.3.0: link between a commitment and a GLPI contract
        if (!$DB->fieldExists(Db::COMMITMENTS, 'contracts_id')) {
            $DB->doQuery('ALTER TABLE `' . Db::COMMITMENTS . "` ADD COLUMN `contracts_id` int {$sign} NOT NULL DEFAULT '0', ADD KEY `contracts_id` (`contracts_id`)");
        }
    }

    /**
     * Notification "Azure Cost alert" (e-mail) with its template. The template only uses tags, so
     * it is the same in every language; texts are built by the plugin in the language of the instance.
     * Recipients: the GLPI administrator and the administrator profile of the plugin (both editable).
     */
    private static function installNotification(): void
    {
        global $DB;

        if (countElementsInTable('glpi_notifications', ['itemtype' => Alert::class])) {
            return;
        }
        $template = new \NotificationTemplate();
        $tid = (int) $template->add(['name' => 'Azure Cost alert', 'itemtype' => Alert::class]);
        if ($tid <= 0) {
            return;
        }
        (new \NotificationTemplateTranslation())->add([
            'notificationtemplates_id' => $tid, 'language' => '',
            'subject' => '##azurecost.title##',
            'content_text' => "##azurecost.kind##: ##azurecost.title##\n\n##azurecost.message##\n\n##azurecost.organization##\n##azurecost.url##",
            'content_html' => '&lt;p&gt;&lt;strong&gt;##azurecost.kind##: ##azurecost.title##&lt;/strong&gt;&lt;/p&gt;&lt;p&gt;##azurecost.message##&lt;/p&gt;'
                . '&lt;p&gt;##azurecost.organization##&lt;br /&gt;&lt;a href="##azurecost.url##"&gt;##azurecost.url##&lt;/a&gt;&lt;/p&gt;',
        ]);
        $nid = (int) (new \Notification())->add([
            'name' => 'Azure Cost alert', 'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 1,
            'itemtype' => Alert::class, 'event' => 'alert',
        ]);
        if ($nid <= 0) {
            return;
        }
        $DB->insert('glpi_notifications_notificationtemplates', ['notifications_id' => $nid, 'mode' => 'mailing', 'notificationtemplates_id' => $tid]);
        $DB->insert('glpi_notificationtargets', ['notifications_id' => $nid, 'type' => \Notification::USER_TYPE, 'items_id' => \Notification::GLOBAL_ADMINISTRATOR]);
        $admin = (int) (\Config::getConfigurationValues(Config::CONTEXT, ['profile_admin_id'])['profile_admin_id'] ?? 0);
        if ($admin > 0) {
            $DB->insert('glpi_notificationtargets', ['notifications_id' => $nid, 'type' => \Notification::PROFILE_TYPE, 'items_id' => $admin]);
        }
    }

    private static function uninstallNotification(): void
    {
        global $DB;

        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => Alert::class]]) as $row) {
            $DB->delete('glpi_notificationtargets', ['notifications_id' => $row['id']]);
            $DB->delete('glpi_notifications_notificationtemplates', ['notifications_id' => $row['id']]);
            $DB->delete('glpi_notifications', ['id' => $row['id']]);
        }
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_notificationtemplates', 'WHERE' => ['itemtype' => Alert::class]]) as $row) {
            $DB->delete('glpi_notificationtemplatetranslations', ['notificationtemplates_id' => $row['id']]);
            $DB->delete('glpi_notificationtemplates', ['id' => $row['id']]);
        }
    }

    /** Profiles that administer GLPI (config: update) receive everything, only when the right is created. */
    private static function installRights(): void
    {
        global $DB;

        $all = [Cost::$rightname => READ | UPDATE, Config::RIGHT => READ | UPDATE];
        $new = array_filter(
            $all,
            static fn ($right) => !countElementsInTable('glpi_profilerights', ['name' => $right]),
            ARRAY_FILTER_USE_KEY
        );
        if (!$new) {
            return;
        }
        ProfileRight::addProfileRights(array_keys($new));
        $admins = $DB->request(['SELECT' => 'profiles_id', 'FROM' => 'glpi_profilerights',
            'WHERE' => ['name' => 'config', 'rights' => ['&', UPDATE]]]);
        foreach ($admins as $row) {
            ProfileRight::updateProfileRights($row['profiles_id'], $new);
            if ((int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) === (int) $row['profiles_id']) {
                foreach ($new as $right => $value) {
                    $_SESSION['glpiactiveprofile'][$right] = $value;
                }
            }
        }
    }

    /**
     * Two ready-to-use profiles: a viewer (read-only panel) and an administrator (budgets,
     * commitments and settings). Names follow the default language of the GLPI instance and
     * can be renamed afterwards; the plugin keeps track of them by id.
     */
    private static function installProfiles(): void
    {
        global $CFG_GLPI;

        Plugin::loadLang('azurecost', (string) ($CFG_GLPI['language'] ?? 'en_GB'));
        $wanted = [
            'profile_viewer_id' => [
                __('Azure Cost - Viewer', 'azurecost'),
                __('Read-only access to the Azure Cost panel. Created by the Azure Cost plugin.', 'azurecost'),
                [Cost::$rightname => READ, Config::RIGHT => 0],
            ],
            'profile_admin_id' => [
                __('Azure Cost - Administrator', 'azurecost'),
                __('Azure Cost panel, budgets, commitments and plugin settings. Created by the Azure Cost plugin.', 'azurecost'),
                [Cost::$rightname => READ | UPDATE, Config::RIGHT => READ | UPDATE],
            ],
        ];
        $stored = \Config::getConfigurationValues(Config::CONTEXT, array_keys($wanted));
        foreach ($wanted as $key => [$name, $comment, $rights]) {
            $profile = new Profile();
            $id = (int) ($stored[$key] ?? 0);
            if ($id > 0 && $profile->getFromDB($id)) {
                continue;   // already there: rights adjusted by the administrator are preserved
            }
            $found = $profile->find(['name' => $name], [], 1);
            if ($found) {
                $id = (int) array_key_first($found);
            } else {
                $id = (int) $profile->add(['name' => $name, 'interface' => 'central', 'comment' => $comment]);
                if ($id > 0) {
                    ProfileRight::updateProfileRights($id, $rights);
                }
            }
            if ($id > 0) {
                \Config::setConfigurationValues(Config::CONTEXT, [$key => $id]);
            }
        }
    }
}
