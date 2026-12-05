<?php
declare(strict_types=1);

/**
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link      https://cakephp.org CakePHP(tm) Project
 * @since     3.0.0
 * @license   https://opensource.org/licenses/mit-license.php MIT License
 */

use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Chronos\Chronos;
use Cake\Core\Configure;
use Cake\TestSuite\ConnectionHelper;
use Migrations\TestSuite\Migrator;

/**
 * Test runner bootstrap.
 *
 * Add additional configuration/setup your application needs when running
 * unit tests in this file.
 */
require dirname(__DIR__) . '/vendor/autoload.php';

require dirname(__DIR__) . '/config/bootstrap.php';

foreach (['default', '_cake_core_', '_cake_translations_', '_cake_model_'] as $cachePool) {
    if (Cache::getConfig($cachePool) !== null) {
        Cache::drop($cachePool);
    }
    Cache::setConfig($cachePool, ['className' => ArrayEngine::class]);
}

if (empty($_SERVER['HTTP_HOST']) && !Configure::read('App.fullBaseUrl')) {
    Configure::write('App.fullBaseUrl', 'http://localhost');
}

// Fixate now to avoid one-second-leap-issues
Chronos::setTestNow(Chronos::now());

// Fixate sessionid early on, as php7.2+
// does not allow the sessionid to be set after stdout
// has been written to.
session_id('cli');

// Connection aliasing needs to happen before migrations are run.
// Otherwise, table objects inside migrations would use the default datasource
ConnectionHelper::addTestAliases();

// Use migrations to build test database schema.
//
// Will rebuild the database if the migration state differs
// from the migration history in files.
//
// If you are not using CakePHP's migrations you can
// hook into your migration tool of choice here or
// load schema from a SQL dump file with
// use Cake\TestSuite\Fixture\SchemaLoader;
// (new SchemaLoader())->loadSqlFiles('./tests/schema.sql', 'test');

(new Migrator())->run();

// Pastikan tabel pada database test SQLite menggunakan nama singular sesuai Table classes
$testConnection = \Cake\Datasource\ConnectionManager::get('test');
$driver = $testConnection->getDriver();
if ($driver instanceof \Cake\Database\Driver\Sqlite) {
    $testConnection->execute('PRAGMA foreign_keys = OFF');
    $tableRenames = [
        'auth_tokens' => 'auth_token',
        'izins' => 'izin',
        'presensis' => 'presensi',
        'kamars' => 'kamar',
        'lantais' => 'lantai',
        'gedungs' => 'gedung',
        'users' => 'user',
    ];
    foreach ($tableRenames as $oldName => $newName) {
        $oldExists = $testConnection->execute(
            "SELECT name FROM sqlite_master WHERE type='table' AND name=?",
            [$oldName]
        )->fetch();
        $newExists = $testConnection->execute(
            "SELECT name FROM sqlite_master WHERE type='table' AND name=?",
            [$newName]
        )->fetch();
        if ($oldExists && !$newExists) {
            $testConnection->execute("ALTER TABLE {$oldName} RENAME TO {$newName}");
        }
    }
    $testConnection->execute('PRAGMA foreign_keys = ON');
}
