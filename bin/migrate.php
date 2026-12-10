<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Autoload.php';

use NightWatch\Config;
use NightWatch\Database\Connection;

$cfg = Config::load()['db'];
$dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $cfg['host'], $cfg['port']);
$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$dbName = str_replace('`', '``', $cfg['name']);
$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
$pdo->exec("USE `{$dbName}`");

Connection::ensureSchema($pdo);
echo "Migration completed successfully on database `{$cfg['name']}`.\n";
