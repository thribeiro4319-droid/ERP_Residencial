<?php

declare(strict_types=1);

// Webhook da WhatsApp Cloud API (Meta) — alternativa ao WAHA.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Erp\Core\App;
use Erp\Core\Cofre;
use Erp\WhatsApp\AssinaturaInvalida;
use Erp\WhatsApp\Central;

App::iniciar();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $token = Cofre::ler('meta_verify_token');
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && $token && hash_equals($token, (string) ($_GET['hub_verify_token'] ?? ''))) {
        header('Content-Type: text/plain');
        echo (string) ($_GET['hub_challenge'] ?? '');
        exit;
    }
    http_response_code(403);
    exit;
}
$central = new Central();
try {
    $ids = $central->receber('meta', (string) file_get_contents('php://input'), function_exists('getallheaders') ? (getallheaders() ?: []) : []);
} catch (AssinaturaInvalida) {
    http_response_code(401);
    exit;
}
http_response_code(200);
echo 'OK';
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
ignore_user_abort(true);
set_time_limit(180);
foreach ($ids as $id) {
    $central->processar($id);
}
