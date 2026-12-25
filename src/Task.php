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
use DBConnection;
use Glpi\RichText\RichText;
use Migration;
use Planning;
use TicketCost;
use TicketTask;
use User;

class Task extends CommonDBTM
{
    public static string $rightname = 'task';

    /**
     * {@inheritdoc}
     */
    public static function getTypeName($nb = 0): string
    {
        return __('Costs', 'costs');
    }

    /**
     * A task created already done gets its cost
     *
     * @param  TicketTask $task
     * @return void
     */
    public static function taskAdd(TicketTask $task): void
    {
        if (!isset($task->input['state']) || $task->fields['state'] != Planning::DONE) {
            return;
        }
        $config = self::getConfigForTicket((int) $task->fields['tickets_id']);
        if ($config !== null) {
            self::addCost($task, $task->fields, $config);
        }
    }

    /**
     * A done task gets its cost, or has it updated
     *
     * @param  TicketTask $task
     * @return void
     */
    public static function preTaskUpdate(TicketTask $task): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        // Another plugin can cancel the update
        if (!is_array($task->input)) {
            return;
        }
        // The task as it will be after this update
        $values = $task->input + $task->fields;
        if ($values['state'] != Planning::DONE) {
            return;
        }
        $config = self::getConfigForTicket((int) $task->fields['tickets_id']);
        if ($config === null || ($values['is_private'] && !$config->fields['cost_private'])) {
            return;
        }

        $links = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['tasks_id' => $task->fields['id']]]);
        if (count($links) === 0) {
            self::addCost($task, $values, $config);
            return;
        }

        $input = [
            'comment'    => self::getComment($values),
            'actiontime' => $values['actiontime'],
        ];
        if (array_key_exists('begin', $task->input)) {
            $input['begin_date'] = $task->input['begin'];
        }
        if (array_key_exists('end', $task->input)) {
            $input['end_date'] = $task->input['end'];
        }
        // Another technician costs another rate. Otherwise the cost keeps the rate it was created with,
        // so that new rates do not change past work.
        if ((int) $values['users_id_tech'] !== (int) $task->fields['users_id_tech']) {
            $input += self::getRates($config, (int) $values['users_id_tech']);
            $input['name'] = self::getCostName($task, $values);
        }
        foreach ($links as $link) {
            (new TicketCost())->update(['id' => $link['costs_id']] + $input);
        }
    }

    /**
     * Cost settings for a ticket, or null when its tasks get no cost
     *
     * @param  int $tickets_id
     * @return Entity|null
     */
    private static function getConfigForTicket(int $tickets_id): ?Entity
    {
        $ticket = new \Ticket();
        if (!$ticket->getFromDB($tickets_id)) {
            return null;
        }
        $config = Entity::getEffective((int) $ticket->fields['entities_id']);

        return $config->fields['all_tickets'] || Ticket::isBillable($tickets_id) ? $config : null;
    }

    /**
     * Rates of a technician: those of their default profile in the entity, or those of the entity
     *
     * @param  Entity $config
     * @param  int    $users_id_tech
     * @return array{cost_time:float,cost_fixed:float}
     */
    private static function getRates(Entity $config, int $users_id_tech): array
    {
        $user = new User();
        $user->getFromDB($users_id_tech);
        $rates = new EntityProfile();
        $has_own_rates = $rates->getFromDBByCrit([
            'entities_id' => $config->fields['entities_id'],
            'profiles_id' => (int) ($user->fields['profiles_id'] ?? 0),
        ]);
        $fields = $has_own_rates ? $rates->fields : $config->fields;

        return ['cost_time' => (float) $fields['time_cost'], 'cost_fixed' => (float) $fields['fixed_cost']];
    }

    /**
     * Add the cost of a done task, unless it is free or private without costs
     *
     * @param  TicketTask $task
     * @param  array<string,mixed> $values fields of the task once saved
     * @param  Entity $config
     * @return void
     */
    private static function addCost(TicketTask $task, array $values, Entity $config): void
    {
        $rates = self::getRates($config, (int) $values['users_id_tech']);
        if (max($rates) <= 0 || ($values['is_private'] && !$config->fields['cost_private'])) {
            return;
        }

        $ticket = new \Ticket();
        $ticket->getFromDB((int) $task->fields['tickets_id']);
        $cost_id = (new TicketCost())->add($rates + [
            'tickets_id'  => $task->fields['tickets_id'],
            'name'        => self::getCostName($task, $values),
            'comment'     => self::getComment($values),
            'begin_date'  => $values['begin'] ?? null,
            'end_date'    => $values['end'] ?? null,
            'actiontime'  => $values['actiontime'],
            'entities_id' => $ticket->fields['entities_id'],
        ]);
        if ($cost_id) {
            (new self())->add(['tasks_id' => $task->fields['id'], 'costs_id' => $cost_id]);
        }
    }

    /**
     * @param  TicketTask $task
     * @param  array<string,mixed> $values fields of the task once saved
     * @return string
     */
    private static function getCostName(TicketTask $task, array $values): string
    {
        return $task->fields['id'] . '_' . $values['users_id_tech'];
    }

    /**
     * Comment of a cost, with the task's description if so configured
     *
     * @param  array<string,mixed> $values fields of the task once saved
     * @return string
     */
    private static function getComment(array $values): string
    {
        $comment = __('Automatically generated by GLPI') . ' -> Costs Plugin';
        if (Config::getConfig()->fields['taskdescription']) {
            $comment = self::taskContentAsComment((string) $values['content']) . " \n" . $comment;
        }

        return $comment;
    }

    /**
     * taskPurge
     *
     * @param  TicketTask $task
     * @return void
     */
    public static function taskPurge(TicketTask $task): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $query = [
            'FROM' => self::getTable(),
            'WHERE' => [
                'tasks_id' => $task->fields['id'],
            ],
        ];
        $req = $DB->request($query);
        foreach ($req as $row) {
            $cost = new TicketCost();
            $cost->delete(['id' => $row['costs_id']]);
            $taskcost = new self();
            $taskcost->deleteByCriteria(['id' => $row['id']]);
        }
    }

    /**
     * Format task content as comment cleaning html tags and reduce it to text length
     *
     * @param  string $content
     * @return string
     */
    private static function taskContentAsComment(string $content): string
    {
        // stored raw: GLPI escapes on output
        $content = RichText::getTextFromHtml($content);
        // longtext to text
        $tagline = " \n" . __('Automatically generated by GLPI') . ' -> Costs Plugin';
        $total = 65535 - strlen($tagline);
        if (strlen($content) > $total) {
            // cut on bytes without breaking a multibyte character
            $content = mb_strcut($content, 0, $total);
        }
        return $content;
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

        $default_charset    = DBConnection::getDefaultCharset();
        $default_collation  = DBConnection::getDefaultCollation();
        $default_key_sign   = DBConnection::getDefaultPrimaryKeySignOption();

        $table = self::getTable();
        if (!$DB->tableExists($table)) {
            $migration->displayMessage("Installing $table");

            $query = "CREATE TABLE IF NOT EXISTS `$table` (
                `id` INT {$default_key_sign} NOT NULL auto_increment,
                `tasks_id` INT {$default_key_sign} NOT NULL,
                `costs_id` INT {$default_key_sign} NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                KEY `tasks_id` (`tasks_id`),
                KEY `costs_id` (`costs_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
            $DB->doQuery($query);
        } else {
            $migration->changeField($table, 'costs_id', 'costs_id', 'fkey');
        }

        $migration->executeMigration();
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
