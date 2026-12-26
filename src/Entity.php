<?php

/**
 * -------------------------------------------------------------------------
 * Costs plugin for GLPI
 * Copyright (C) 2018 - 2026 by the TICGAL Team.
 *
 * https://github.com/ticgal/costs
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This file is part of the Costs plugin.
 *
 * Costs plugin is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * Costs plugin is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Costs. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @package   Costs
 * @author    the TICGAL team
 * @copyright Copyright (C) 2018 - 2026 TICGAL team
 * @license   AGPL License 3.0 or (at your option) any later version
 *             http://www.gnu.org/licenses/agpl-3.0-standalone.html
 * @link      https://tic.gal
 * @since     2018
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Costs;

use CommonDBTM;
use CommonGLPI;
use DBConnection;
use Dropdown;
use Glpi\DBAL\QuerySubQuery;
use Html;
use Migration;

class Entity extends CommonDBTM
{
    public static string $rightname = 'entity';

    /**
     * {@inheritdoc}
     */
    public static function getTypeName($nb = 0): string
    {
        return __('Costs', 'costs');
    }

    /**
     * {@inheritdoc}
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        switch ($item::getType()) {
            case \Entity::getType():
                return self::createTabEntry(self::getTypeName());
        }
        return '';
    }

    /**
     * {@inheritdoc}
     */
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        switch ($item::getType()) {
            case \Entity::getType():
                if ($item instanceof \Entity) {
                    return self::displayTabForEntity($item);
                }
                return false;
        }

        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function getEmpty(): bool
    {
        $is_loaded = parent::getEmpty();
        // GLPI leaves numbers as an empty text
        foreach (['entities_id', 'fixed_cost', 'time_cost', 'cost_private', 'auto_cost', 'all_tickets', 'inheritance'] as $field) {
            $this->fields[$field] = 0;
        }

        return $is_loaded;
    }

    /**
     * getFromDBByEntity
     *
     * @param  int $entities_id
     * @return bool
     */
    public function getFromDBByEntity(int $entities_id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        // Never create settings for an entity that does not exist; callers get the defaults
        if ($entities_id < 0 || !countElementsInTable(\Entity::getTable(), ['id' => $entities_id])) {
            $this->getEmpty();
            return false;
        }

        $req = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['entities_id' => $entities_id]]);

        if (count($req)) {
            foreach ($req as $result) {
                $this->fields = $result;
            }
            return true;
        } else {
            if ($entities_id > 0) {
                $id = $this->add(['entities_id' => $entities_id, 'inheritance' => 1]);
            } else {
                $id = $this->add(['entities_id' => $entities_id]);
            }
            if (!$id || !$this->getFromDB($id)) {
                $this->getEmpty();
            }
            return false;
        }
    }

    /**
     * Settings that apply to an entity: its own, or those of the parent it inherits from
     *
     * @param  int $entities_id
     * @return self
     */
    public static function getEffective(int $entities_id): self
    {
        $config = new self();
        $config->getFromDBByEntity($entities_id);
        if ($config->fields['inheritance']) {
            $config->getFromDB(self::getConfigID($entities_id));
        }

        return $config;
    }

    /**
     * displayTabForEntity
     *
     * @param  \Entity $entity
     * @return bool
     */
    public static function displayTabForEntity(\Entity $entity): bool
    {
        $ID = (int) $entity->getField('id');
        if (!$entity->can($ID, READ)) {
            return false;
        }
        $canedit = $entity->can($ID, UPDATE);
        $cost_config = new self();
        $cost_config->getFromDBByEntity($ID);
        $inheritance = $cost_config->fields['inheritance'];
        $config_id = (int) $cost_config->fields['id'];

        $inherited_style = 'color:rgb(34, 77, 194);padding: 5px;margin: 3px 0;border: 1px solid transparent;'
            . 'border-radius: 2px;background-color: rgba(34, 77, 194, .1);white-space: nowrap;font-style: italic;display: table;';
        $inherited = static fn(string $value): string => "<div style='" . $inherited_style . "'>"
            . "<i style='margin-right: 2px;' class='ti ti-corner-left-down'></i>" . htmlescape($value) . '</div>';

        $rand = mt_rand();
        $out = "<form name='costentity_form$rand' id='costentity_form$rand' method='post' action='";
        $out .= htmlescape(self::getFormUrl()) . "'>";
        $out .= "<table class='tab_cadre_fixe'>";

        if ($ID > 0) {
            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td style='width: 400px;'>" . htmlescape(__('Inheritance of the parent entity')) . "</td><td>";
            $out .= Dropdown::showYesNo("inheritance", $cost_config->fields['inheritance'], -1, ['display' => false, 'use_checkbox' => true]);
            $out .= "</td></tr>\n";
        }

        if ($inheritance == 1) {
            $parent_id = self::getConfigID((int) $entity->fields['entities_id']);
            $cost_config->getFromDB($parent_id);
            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Fixed cost')) . "</td>";
            $out .= "<td>" . $inherited((string) $cost_config->fields['fixed_cost']);
            $out .= "</td></tr>\n";

            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Time cost')) . "</td><td>";
            $out .= $inherited((string) $cost_config->fields['time_cost']);
            $out .= "</td></tr>\n";

            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Private task')) . "</td><td>";
            $out .= $inherited(Dropdown::getYesNo($cost_config->fields['cost_private']));
            $out .= "</td></tr>\n";

            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Auto billable ticket')) . "</td><td>";
            $out .= $inherited(Dropdown::getYesNo($cost_config->fields['auto_cost']));
            $out .= "</td></tr>\n";

            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Tickets with costs', 'costs')) . "</td><td>";
            $out .= $inherited(self::getScopes()[(int) $cost_config->fields['all_tickets']]);
            $out .= "</td></tr>\n";
        } else {
            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Fixed cost')) . "</td><td>";
            $out .= "<input size='5' step='" . htmlescape((string) PLUGIN_COSTS_NUMBER_STEP) . "' type='number' name='fixed_cost' value='"
                . htmlescape((string) $cost_config->fields['fixed_cost']) . "'>";
            $out .= "</td></tr>\n";

            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Time cost')) . "</td><td>";
            $out .= "<input size='5' step='" . htmlescape((string) PLUGIN_COSTS_NUMBER_STEP) . "' type='number' name='time_cost' value='"
                . htmlescape((string) $cost_config->fields['time_cost']) . "'>";
            $out .= "</td></tr>\n";

            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Private task')) . "</td><td>";
            $out .= Dropdown::showYesNo("cost_private", $cost_config->fields['cost_private'], -1, ['display' => false]);
            $out .= "</td></tr>\n";

            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Auto billable ticket')) . "</td><td>";
            $out .= Dropdown::showYesNo("auto_cost", $cost_config->fields['auto_cost'], -1, ['display' => false]);
            $out .= "</td></tr>\n";

            $out .= "<tr class='tab_bg_1'>";
            $out .= "<td>" . htmlescape(__('Tickets with costs', 'costs')) . "</td><td>";
            $out .= Dropdown::showFromArray("all_tickets", self::getScopes(), [
                'value'   => (int) $cost_config->fields['all_tickets'],
                'display' => false,
            ]);
            $out .= "</td></tr>\n";
        }

        if ($canedit) {
            $out .= "<tr><td class='tab_bg_2 right'>";
            $out .= "<input type='submit' name='plugin_cost_update' value='" . htmlescape(_sx('button', 'Update')) . "' class='btn btn-primary'>";
            $out .= "<input type='hidden' name='id' value='" . $config_id . "'>";
            $out .= "</td></tr>";
        }
        $out .= "</table>";
        $out .= Html::closeForm(false);

        echo $out;

        if ($inheritance != 1) {
            EntityProfile::showForEntity($entity);
        } else {
            EntityProfile::showForParent((int) $cost_config->fields['entities_id']);
        }

        return true;
    }

    /**
     * Choices of the "Tickets with costs" setting, by value of the all_tickets field
     *
     * @return array<int,string>
     */
    private static function getScopes(): array
    {
        return [
            0 => __('Billable tickets only', 'costs'),
            1 => __('All tickets', 'costs'),
        ];
    }

    /**
     * Only the cost settings can be changed: the row stays attached to its entity.
     *
     * {@inheritdoc}
     */
    public function prepareInputForUpdate($input)
    {
        unset($input['entities_id']);
        // The root entity has no parent to inherit from
        if ((int) ($this->fields['entities_id'] ?? 0) === 0) {
            unset($input['inheritance']);
        }
        foreach (['fixed_cost', 'time_cost'] as $field) {
            if (isset($input[$field])) {
                $input[$field] = (float) $input[$field];
            }
        }
        foreach (['cost_private', 'auto_cost', 'all_tickets', 'inheritance'] as $field) {
            if (isset($input[$field])) {
                $input[$field] = (int) (bool) $input[$field];
            }
        }

        return parent::prepareInputForUpdate($input);
    }

    /**
     * getConfigID
     *
     * @param  int $entities_id
     * @return int
     */
    public static function getConfigID(int $entities_id): int
    {
        $config = new self();
        $config->getFromDBByEntity($entities_id);

        if ($config->fields['inheritance']) {
            $entity = new \Entity();
            if ($entity->getFromDB($entities_id) && $entity->fields['entities_id'] != $entities_id) {
                return self::getConfigID($entity->fields['entities_id']);
            }
        }

        return $config->fields['id'] ?? 0;
    }

    public static function getIcon(): string
    {
        return PLUGIN_COSTS_ICON;
    }

    /**
     * Remove the cost settings and per-profile rates of a purged entity (ITEM_PURGE hook)
     *
     * @param  \Entity $entity
     * @return void
     */
    public static function cleanForEntity(\Entity $entity): void
    {
        $criteria = ['entities_id' => $entity->getID()];
        (new self())->deleteByCriteria($criteria, true);
        (new EntityProfile())->deleteByCriteria($criteria, true);
    }

    /**
     * install
     *
     * @param  Migration $migration
     * @return void
     */
    public static function install(Migration $migration): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $default_charset = DBConnection::getDefaultCharset();
        $default_collation = DBConnection::getDefaultCollation();
        $default_key_sign = DBConnection::getDefaultPrimaryKeySignOption();

        $table = self::getTable();

        if (!$DB->tableExists($table)) {
            $migration->displayMessage("Installing $table");

            $query = "CREATE TABLE IF NOT EXISTS `$table` (
                `id` int {$default_key_sign} NOT NULL auto_increment,
                `entities_id` int {$default_key_sign} NOT NULL DEFAULT '0',
                `fixed_cost` float NOT NULL default '0',
                `time_cost` float NOT NULL default '0',
                `cost_private` tinyint NOT NULL DEFAULT '0',
                `auto_cost` tinyint NOT NULL DEFAULT '0',
                `all_tickets` tinyint NOT NULL DEFAULT '0',
                `inheritance` tinyint NOT NULL DEFAULT '0',
                PRIMARY KEY (id),
                KEY entities_id (entities_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
            $DB->doQuery($query);
        } else {
            if (!$DB->fieldExists($table, 'auto_cost')) {
                $migration->displayMessage("Upgrading $table");
                $migration->addField($table, 'auto_cost', 'boolean');
                $migration->migrationOneTable($table);
            }
            if (!$DB->fieldExists($table, 'inheritance')) {
                $migration->displayMessage("Upgrading $table");
                $migration->addField($table, 'inheritance', 'boolean');
                $migration->migrationOneTable($table);
            }
            if (!$DB->fieldExists($table, 'all_tickets')) {
                $migration->displayMessage("Upgrading $table");
                $migration->addField($table, 'all_tickets', 'boolean', ['after' => 'auto_cost']);
                $migration->migrationOneTable($table);
            }
        }
        $migration->executeMigration();

        // Settings left behind by entities purged before the ITEM_PURGE hook existed
        $DB->delete($table, [
            'NOT' => [
                'entities_id' => new QuerySubQuery([
                    'SELECT' => 'id',
                    'FROM'   => \Entity::getTable(),
                ]),
            ],
        ]);
    }

    /**
     * uninstall
     *
     * @param  Migration $migration
     * @return void
     */
    public static function uninstall(Migration $migration): void
    {
        $table = self::getTable();
        $migration->displayMessage("Uninstalling $table");
        $migration->dropTable($table);
    }
}
