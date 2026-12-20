<?php

declare(strict_types=1);

namespace Erp;

use GuzzleHttp\Client;

/** Integração com a WhatsApp Cloud API (Meta). O número só recebe mensagens. */
final class WhatsApp
{
    public static function assinaturaValida(string $corpo, ?string $cabecalho): bool
    {
        $segredo = App::config('whatsapp')['app_secret'] ?? '';
        if ($segredo === '' || !$cabecalho || !str_starts_with($cabecalho, 'sha256=')) {
            return false;
        }
        return hash_equals('sha256=' . hash_hmac('sha256', $corpo, $segredo), $cabecalho);
    }

    public static function remetentePermitido(string $numero): bool
    {
        $lista = App::config('whatsapp')['remetentes_permitidos'] ?? [];
        if (!$lista) {
            return true;
        }
        $numero = Util::soDigitos($numero);
        foreach ($lista as $permitido) {
            $permitido = Util::soDigitos($permitido);
            // O WhatsApp às vezes omite o 9º dígito de celulares brasileiros
            if ($numero === $permitido || self::semNonoDigito($numero) === self::semNonoDigito($permitido)) {
                return true;
            }
        }
        return false;
    }

    private static function semNonoDigito(string $n): string
    {
        return (strlen($n) === 13 && str_starts_with($n, '55') && $n[4] === '9') ? substr($n, 0, 4) . substr($n, 5) : $n;
    }

    /**
     * Baixa uma mídia recebida.
     * @return array{conteudo:string,mime:string}
     */
    public static function baixarMidia(string $mediaId): array
    {
        $cfg = App::config('whatsapp');
        $http = new Client(['timeout' => 30]);
        $auth = ['Authorization' => 'Bearer ' . $cfg['access_token']];
        $base = 'https://graph.facebook.com/' . ($cfg['graph_version'] ?? 'v23.0');

        $info = json_decode((string) $http->get("$base/" . rawurlencode($mediaId), ['headers' => $auth])->getBody(), true);
        if (empty($info['url'])) {
            throw new \RuntimeException('A Meta não devolveu a URL da mídia');
        }
        $resp = $http->get($info['url'], ['headers' => $auth]);
        return ['conteudo' => (string) $resp->getBody(), 'mime' => $info['mime_type'] ?? $resp->getHeaderLine('Content-Type')];
    }

    /**
     * Extrai as mensagens do JSON do webhook e põe na fila.
     * @return list<int> ids da fila
     */
    public static function enfileirar(array $payload): array
    {
        $ids = [];
        $db = App::db();
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                foreach ($change['value']['messages'] ?? [] as $msg) {
                    $de = (string) ($msg['from'] ?? '');
                    $status = self::remetentePermitido($de) ? 'novo' : 'ignorado';
                    $st = $db->prepare('INSERT IGNORE INTO whatsapp_fila (message_id, remetente, tipo, payload, status) VALUES (?, ?, ?, ?, ?)');
                    $st->execute([$msg['id'] ?? uniqid('msg', true), $de, $msg['type'] ?? '?', json_encode($msg), $status]);
                    if ($st->rowCount() && $status === 'novo') {
                        $ids[] = (int) $db->lastInsertId();
                    }
                }
            }
        }
        return $ids;
    }
}
