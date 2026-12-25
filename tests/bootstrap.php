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

// Boots a GLPI 12 test instance (GLPI_ROOT, or the one this plugin is in) as the `glpi` super-admin,
// with the plugin installed and active.

$glpi_root = getenv('GLPI_ROOT') ?: dirname(__DIR__, 3);
if (!is_file($glpi_root . '/vendor/autoload.php')) {
    echo "GLPI root not found: set GLPI_ROOT to a GLPI 12 source checkout.\n";
    exit(1);
}

chdir($glpi_root);
require_once $glpi_root . '/vendor/autoload.php';

$GLOBALS['kernel'] = $kernel = new \Glpi\Kernel\Kernel(\Glpi\Application\Environment::TESTING->value);
$kernel->boot();

// The cache outlives the disposable test database: ids start again and would find old values
$GLOBALS['GLPI_CACHE']->clear();

// A real login: a hand-built session fails Session::checkRight()
\Session::start();
if (!(new \Auth())->login('glpi', 'glpi', true)) {
    echo "Could not log in as glpi/glpi on the test database.\n";
    exit(1);
}
$profiles = array_keys($_SESSION['glpiprofiles'] ?? []);
\Session::changeProfile($profiles[0]);
\Session::changeActiveEntities(0, true);

if (!\Plugin::isPluginActive('costs')) {
    $plugin = new \Plugin();
    $plugin->checkPluginState('costs');
    $plugin->getFromDBByCrit(['directory' => 'costs']);
    $plugin->install($plugin->getID());
    $plugin->activate($plugin->getID());
    $plugin->bootPlugins();
    $plugin->init();
}
if (!\Plugin::isPluginActive('costs')) {
    echo "The costs plugin could not be activated.\n";
    exit(1);
}
