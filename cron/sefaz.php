<?php

declare(strict_types=1);

// Cron do cPanel (a cada hora):  php /home/USUARIO/erp/cron/sefaz.php
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $r = Erp\Sefaz::sincronizar();
} catch (Throwable $e) {
    $r = 'Erro: ' . $e->getMessage();
}
Erp\App::log('sefaz', $r);
echo $r, PHP_EOL;
