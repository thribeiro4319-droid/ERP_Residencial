<?php

declare(strict_types=1);

// Gera uma chave mestra nova para o cofre: php bin/gerar-chave.php
// Guarde-a com cuidado: sem ela, certificados e credenciais não podem ser lidos.
require dirname(__DIR__) . '/vendor/autoload.php';

echo Erp\Core\Cofre::gerarChave(), PHP_EOL;
