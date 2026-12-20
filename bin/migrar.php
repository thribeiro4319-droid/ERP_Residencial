<?php

declare(strict_types=1);

// Aplica as migrations pendentes: php bin/migrar.php
require dirname(__DIR__) . '/vendor/autoload.php';

use Erp\Core\App;
use Erp\Core\Migrador;

App::iniciar();
for ($i = 1; ; $i++) {
    try {
        $db = App::db();
        break;
    } catch (\PDOException $e) {
        if ($i >= 30) {
            fwrite(STDERR, "Banco indisponível: {$e->getMessage()}\n");
            exit(1);
        }
        sleep(2); // aguarda o banco subir (docker)
    }
}
$feitas = Migrador::migrar($db);
echo $feitas ? 'Aplicadas: ' . implode(', ', $feitas) . "\n" : "Banco já atualizado.\n";
