<?php

/**
 * -------------------------------------------------------------------------
 * Costs plugin for GLPI
 * Copyright (C) 2018 - 2026 by the TICGAL Team.
 * https://tic.gal
 * -------------------------------------------------------------------------
 * LICENSE
 * This file is part of the Costs plugin.
 * Costs plugin is free software; you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 * Costs plugin is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 * You should have received a copy of the GNU Affero General Public License
 * along with Costs. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @package   costs
 * @author    the TICGAL team
 * @copyright Copyright (C) 2018 - 2026 TICGAL team
 * @license   AGPL License 3.0 or (at your option) any later version
 *            http://www.gnu.org/licenses/agpl-3.0-standalone.html
 * @link      https://tic.gal
 * @since     2018
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Costs\Tests;

use CommonDBTM;
use GlpiPlugin\Costs\Entity as CostsEntity;
use GlpiPlugin\Costs\EntityProfile;
use GlpiPlugin\Costs\Ticket as CostsTicket;
use Migration;
use PHPUnit\Framework\TestCase;
use Planning;
use Profile;
use Ticket;
use TicketCost;
use TicketTask;
use User;

/** Costs that tasks get through GLPI's hooks. Each test runs in a transaction that is rolled back. */
final class TaskCostTest extends TestCase
{
    private const HOUR = 3600;

    private int $entities_id;

    protected function setUp(): void
    {
        global $DB;

        parent::setUp();
        $DB->beginTransaction();
        $this->entities_id = $this->createEntity(0);
        $this->configure($this->entities_id, ['inheritance' => 0, 'time_cost' => 30, 'fixed_cost' => 5]);
    }

    protected function tearDown(): void
    {
        global $DB;

        $DB->rollBack();
        parent::tearDown();
    }

    /**
     * @param class-string<CommonDBTM> $itemtype
     * @param array<string,mixed> $input
     */
    private function create(string $itemtype, array $input): int
    {
        $id = (new $itemtype())->add($input);
        $this->assertIsInt($id, "Could not create $itemtype");
        return $id;
    }

    private function createEntity(int $parent): int
    {
        return $this->create(\Entity::class, ['name' => 'Costs test ' . mt_rand(), 'entities_id' => $parent]);
    }

    /** @param array<string,int|float|string> $settings */
    private function configure(int $entities_id, array $settings): void
    {
        $config = new CostsEntity();
        $config->getFromDBByEntity($entities_id);
        $this->assertTrue($config->update(['id' => $config->fields['id']] + $settings));
    }

    private function createTicket(bool $billable, ?int $entities_id = null): int
    {
        return $this->create(Ticket::class, [
            'name' => 'Costs test',
            'content' => 'Costs test',
            'entities_id' => $entities_id ?? $this->entities_id,
            'cost_billable' => (int) $billable,
        ]);
    }

    /** @param array<string,mixed> $input */
    private function createTask(int $tickets_id, array $input = []): int
    {
        return $this->create(TicketTask::class, $input + [
            'tickets_id' => $tickets_id,
            'content' => 'Costs test',
            'state' => Planning::DONE,
            'actiontime' => self::HOUR,
        ]);
    }

    /** @param array<string,mixed> $input */
    private function updateTask(int $tasks_id, array $input): void
    {
        $this->assertTrue((new TicketTask())->update(['id' => $tasks_id] + $input));
    }

    /** Technician whose default profile has its own rates in the test entity. */
    private function createTechnician(float $time_cost, float $fixed_cost = 0): int
    {
        global $DB;

        $profiles_id = $this->create(Profile::class, ['name' => 'Costs test ' . mt_rand(), 'interface' => 'central']);
        $this->create(EntityProfile::class, [
            'entities_id' => $this->entities_id,
            'profiles_id' => $profiles_id,
            'time_cost' => $time_cost,
            'fixed_cost' => $fixed_cost,
        ]);
        $users_id = $this->create(User::class, ['name' => 'costs' . mt_rand()]);
        $DB->update(User::getTable(), ['profiles_id' => $profiles_id], ['id' => $users_id]);
        return $users_id;
    }

    /** @return list<array{int,float,float}> duration in seconds, hourly and fixed cost of each cost */
    private function costs(int $tickets_id): array
    {
        return array_values(array_map(
            static fn(array $cost): array => [(int) $cost['actiontime'], (float) $cost['cost_time'], (float) $cost['cost_fixed']],
            (new TicketCost())->find(['tickets_id' => $tickets_id], ['id']),
        ));
    }

    public function testOnlyBillableTicketsHaveCostsByDefault(): void
    {
        foreach ([true, false] as $billable) {
            $tickets_id = $this->createTicket($billable);
            $this->createTask($tickets_id);
            $this->createTask($tickets_id, ['state' => Planning::TODO]);
            $this->assertSame($billable ? [[self::HOUR, 30.0, 5.0]] : [], $this->costs($tickets_id));
        }
    }

    public function testCostsOnAllTickets(): void
    {
        $this->configure($this->entities_id, ['all_tickets' => 1]);
        $child = $this->createEntity($this->entities_id);

        foreach ([$this->entities_id, $child] as $entities_id) {
            $tickets_id = $this->createTicket(false, $entities_id);
            $this->createTask($tickets_id);
            $tasks_id = $this->createTask($tickets_id, ['state' => Planning::TODO]);
            $this->assertCount(1, $this->costs($tickets_id));

            $this->updateTask($tasks_id, ['state' => Planning::DONE]);
            $this->assertSame([[self::HOUR, 30.0, 5.0], [self::HOUR, 30.0, 5.0]], $this->costs($tickets_id));
            $this->assertFalse(CostsTicket::isBillable($tickets_id), 'Having costs does not make the ticket billable');
        }
    }

    public function testEachTechnicianHasTheirOwnRate(): void
    {
        $tickets_id = $this->createTicket(true);
        $this->createTask($tickets_id, ['users_id_tech' => $this->createTechnician(37.5)]);
        $this->createTask($tickets_id, ['users_id_tech' => $this->createTechnician(50.25, 2.5)]);
        $this->assertSame([[self::HOUR, 37.5, 0.0], [self::HOUR, 50.25, 2.5]], $this->costs($tickets_id));
    }

    public function testChangingTheTechnicianChangesTheRate(): void
    {
        $tickets_id = $this->createTicket(true);
        $tasks_id = $this->createTask($tickets_id, ['users_id_tech' => $this->createTechnician(40)]);

        $users_id = $this->createTechnician(60, 10);
        $this->updateTask($tasks_id, ['users_id_tech' => $users_id]);
        $this->assertSame([[self::HOUR, 60.0, 10.0]], $this->costs($tickets_id));
        $cost = new TicketCost();
        $this->assertTrue($cost->getFromDBByCrit(['tickets_id' => $tickets_id]));
        $this->assertSame($tasks_id . '_' . $users_id, $cost->fields['name']);
    }

    public function testNewRatesDoNotChangePastWork(): void
    {
        $tickets_id = $this->createTicket(true);
        $tasks_id = $this->createTask($tickets_id);
        $this->configure($this->entities_id, ['time_cost' => 99]);

        // Without the status, as a timer or the API saves it
        $this->updateTask($tasks_id, ['actiontime' => 2 * self::HOUR]);
        $this->assertSame([[2 * self::HOUR, 30.0, 5.0]], $this->costs($tickets_id));
    }

    public function testRateWithOnlyAFixedOrNoCost(): void
    {
        $tickets_id = $this->createTicket(true);
        $this->createTask($tickets_id, ['users_id_tech' => $this->createTechnician(0, 15)]);
        $this->createTask($tickets_id, ['users_id_tech' => $this->createTechnician(0)]);
        $this->assertSame([[self::HOUR, 0.0, 15.0]], $this->costs($tickets_id));
    }

    public function testPrivateTasksNeedTheirSetting(): void
    {
        $tickets_id = $this->createTicket(true);
        $tasks_id = $this->createTask($tickets_id, ['is_private' => 1]);
        $this->assertSame([], $this->costs($tickets_id));

        $this->configure($this->entities_id, ['cost_private' => 1]);
        $this->updateTask($tasks_id, ['actiontime' => 60]);
        $this->assertSame([[60, 30.0, 5.0]], $this->costs($tickets_id));
    }

    public function testPurgingLeavesNothingBehind(): void
    {
        $tickets_id = $this->createTicket(true);
        $tasks_id = $this->createTask($tickets_id);
        $this->assertTrue((new TicketTask())->delete(['id' => $tasks_id], true));
        $this->assertSame([], $this->costs($tickets_id));

        $this->assertTrue((new Ticket())->delete(['id' => $tickets_id], true));
        $this->assertSame(0, countElementsInTable(CostsTicket::getTable(), ['tickets_id' => $tickets_id]));
    }

    public function testNoSettingsForAnEntityThatDoesNotExist(): void
    {
        $before = countElementsInTable(CostsEntity::getTable());
        foreach ([-1, 999999999] as $entities_id) {
            $fields = CostsEntity::getEffective($entities_id)->fields;
            $this->assertSame([0, 0, 0], [$fields['time_cost'], $fields['auto_cost'], $fields['all_tickets']]);
        }
        $this->assertSame($before, countElementsInTable(CostsEntity::getTable()));
    }

    public function testRatesAcceptDecimals(): void
    {
        $this->assertSame(0.01, PLUGIN_COSTS_NUMBER_STEP);
    }

    public function testUpgradeKeepsCostsOnBillableTicketsOnly(): void
    {
        global $DB;

        // GLPI refuses changes of the schema in a transaction. The test leaves the table as it was.
        $DB->rollBack();
        $table = CostsEntity::getTable();
        $DB->doQuery("ALTER TABLE `$table` DROP COLUMN `all_tickets`");
        $DB->clearSchemaCache();
        CostsEntity::install(new Migration(PLUGIN_COSTS_VERSION));
        $DB->clearSchemaCache();
        $DB->beginTransaction();

        $this->assertTrue($DB->fieldExists($table, 'all_tickets'));
        $this->assertSame(0, countElementsInTable($table, ['NOT' => ['all_tickets' => 0]]));
    }
}
