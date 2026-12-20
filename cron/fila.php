<?php

declare(strict_types=1);

// Cron do cPanel (a cada 10 minutos):  php /home/USUARIO/erp/cron/fila.php
// Reprocessa mensagens do WhatsApp que falharam ou ficaram para trás.
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/vendor/autoload.php';

Erp\App::config();
$n = Erp\Processador::processarPendentes();
if ($n > 0) {
    Erp\App::log('whatsapp', "Cron processou $n mensagem(ns)");
}
