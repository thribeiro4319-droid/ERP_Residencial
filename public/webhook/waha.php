<?php

declare(strict_types=1);

// Webhook do WAHA. Configure no WAHA: WHATSAPP_HOOK_URL=http://app/webhook/waha.php e WHATSAPP_HOOK_HMAC_KEY.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Erp\Core\App;
use Erp\WhatsApp\AssinaturaInvalida;
use Erp\WhatsApp\Central;

App::iniciar();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
$corpo = (string) file_get_contents('php://input');
$cab = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
$central = new Central();
try {
    $ids = $central->receber('waha', $corpo, $cab);
} catch (AssinaturaInvalida) {
    http_response_code(401);
    exit;
} catch (\Throwable $e) {
    App::log('whatsapp', 'Webhook WAHA: ' . $e->getMessage());
    http_response_code(500); // o WAHA tenta de novo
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
