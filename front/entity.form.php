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
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * Costs plugin is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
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

use GlpiPlugin\Costs\Entity;

if (!Plugin::isPluginActive('costs')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

Session::checkRight('entity', UPDATE);

$cost_config = new Entity();

if (isset($_POST["plugin_cost_update"])) {
    $id = (int) ($_POST['id'] ?? 0);
    // entity UPDATE right and access to the entity the settings belong to
    $cost_config->check($id, UPDATE);

    $input = ['id' => $id];
    foreach (['fixed_cost', 'time_cost', 'cost_private', 'auto_cost', 'inheritance'] as $field) {
        if (isset($_POST[$field])) {
            $input[$field] = $_POST[$field];
        }
    }
    $cost_config->update($input);
    Html::back();
}

throw new \Glpi\Exception\Http\BadRequestHttpException();
