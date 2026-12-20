<?php

declare(strict_types=1);

// Copia para o cofre (criptografado) as chaves que o docker-compose também entrega ao WAHA.
// Roda sozinho na subida do container. Só grava quando a variável existe e mudou.
require dirname(__DIR__) . '/vendor/autoload.php';

use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Core\Cofre;

App::iniciar();
Auditoria::definirAtor('instalacao');

$mapa = [
    'WAHA_API_KEY' => 'waha_api_key',
    'WAHA_HOOK_HMAC_KEY' => 'waha_hmac_key',
];
foreach ($mapa as $env => $nome) {
    $valor = App::env($env);
    if ($valor === null || $valor === '') {
        continue;
    }
    if (Cofre::ler($nome) !== $valor) {
        Cofre::guardar($nome, $valor);
        echo "Cofre: $nome atualizado.\n";
    }
}
