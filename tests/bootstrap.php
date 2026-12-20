<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Erp\Core\App;
use Erp\Core\Cofre;
use Erp\Core\Migrador;

App::iniciar();
if (!str_contains((string) App::env('ERP_DB_DSN'), 'teste')) {
    fwrite(STDERR, "Por segurança, os testes só rodam em um banco cujo nome contém 'teste'.\n");
    exit(1);
}
// Recria o banco de testes do zero e aplica todas as migrations
$pdo = App::db();
$nome = $pdo->query('SELECT DATABASE()')->fetchColumn();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $pdo->exec("DROP TABLE `$t`");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
Migrador::migrar($pdo);
Cofre::definirChave(Cofre::gerarChave());
exec('rm -rf ' . escapeshellarg(App::storage()));
