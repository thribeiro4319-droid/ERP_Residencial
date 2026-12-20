<?php

declare(strict_types=1);

// Endereço para cadastrar no painel da Meta: https://SEU_DOMINIO/webhook.php

use Erp\App;
use Erp\Processador;
use Erp\WhatsApp;

require __DIR__ . '/bootstrap.php';

$cfg = App::config('whatsapp');

// 1) Verificação inicial feita pela Meta
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['hub_mode'] ?? '') === 'subscribe'
        && $cfg['verify_token'] !== ''
        && hash_equals($cfg['verify_token'], (string) ($_GET['hub_verify_token'] ?? ''))) {
        header('Content-Type: text/plain');
        echo (string) ($_GET['hub_challenge'] ?? '');
        exit;
    }
    http_response_code(403);
    exit;
}

// 2) Mensagens recebidas
$corpo = (string) file_get_contents('php://input');
if (!WhatsApp::assinaturaValida($corpo, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null)) {
    http_response_code(401);
    exit;
}

$ids = WhatsApp::enfileirar(json_decode($corpo, true) ?: []);

// Responde 200 imediatamente (a Meta reenvia se demorar) e processa depois
http_response_code(200);
header('Content-Type: text/plain');
echo 'OK';
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} elseif (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
}

ignore_user_abort(true);
set_time_limit(120);
foreach ($ids as $id) {
    Processador::processar($id);
}
