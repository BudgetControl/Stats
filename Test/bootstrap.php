<?php declare(strict_types=1);

$autoload = getenv('STATS_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
$loader = require $autoload;
$loader->addPsr4('Budgetcontrol\\Stats\\', __DIR__ . '/../src/');
$loader->addPsr4('Budgetcontrol\\Stats\\Test\\', __DIR__ . '/');
