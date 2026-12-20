<?php

declare(strict_types=1);

namespace Erp\WhatsApp;

use Erp\Core\App;
use Erp\Core\Cofre;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * WAHA (WhatsApp HTTP API), auto-hospedado na VPS.
 *  - Webhook: evento "message", assinado com HMAC-SHA512 no cabeçalho X-Webhook-Hmac.
 *  - Envio: POST {url}/api/sendText {session, chatId, text}, cabeçalho X-Api-Key.
 *  - Mídia: payload.media.url, baixada com X-Api-Key.
 */
final class Waha implements Provedor
{
    public function __construct(private readonly ?ClientInterface $http = null)
    {
    }

    public function nome(): string
    {
        return 'waha';
    }

    private function url(): string
    {
        return rtrim((string) App::opcao('waha_url', App::env('WAHA_URL', 'http://waha:3000')), '/');
    }

    private function sessao(): string
    {
        return (string) App::opcao('waha_sessao', 'default');
    }

    private function cliente(): ClientInterface
    {
        return $this->http ?? new Client(['timeout' => 30, 'connect_timeout' => 10]);
    }

    private function cabecalhos(): array
    {
        $k = Cofre::ler('waha_api_key');
        return $k ? ['X-Api-Key' => $k] : [];
    }

    public function assinaturaValida(string $corpo, array $cabecalhos): bool
    {
        $chave = Cofre::ler('waha_hmac_key');
        $recebido = strtolower(trim($cabecalhos['x-webhook-hmac'] ?? ''));
        if (!$chave || $recebido === '') {
            return false;
        }
        return hash_equals(hash_hmac('sha512', $corpo, $chave), $recebido);
    }

    public function mensagens(array $payload): array
    {
        if (($payload['event'] ?? '') !== 'message' || !isset($payload['payload'])) {
            return [];
        }
        $p = $payload['payload'];
        if (!empty($p['fromMe'])) {
            return [];
        }
        $chat = (string) ($p['from'] ?? '');
        if ($chat === '' || str_ends_with($chat, '@g.us') || str_ends_with($chat, '@newsletter') || $chat === 'status@broadcast') {
            return []; // ignora grupos, canais e status
        }
        $numero = $this->numeroDe($chat, $p);
        $media = $p['media'] ?? null;
        $mime = is_array($media) ? ($media['mimetype'] ?? null) : null;
        $tipo = 'text';
        if (!empty($p['hasMedia'])) {
            $tipo = ($mime && str_starts_with($mime, 'image/')) ? 'image' : 'document';
        } elseif (trim((string) ($p['body'] ?? '')) === '') {
            $tipo = 'outro';
        }
        return [new MensagemRecebida(
            'waha',
            (string) ($p['id'] ?? uniqid('waha', true)),
            $chat,
            $numero,
            $tipo,
            isset($p['body']) ? (string) $p['body'] : null,
            is_array($media) ? ($media['url'] ?? null) : null,
            $mime,
            is_array($media) ? ($media['filename'] ?? null) : null,
        )];
    }

    /** Descobre o número de telefone. Em contas com "LID" o WhatsApp esconde o número e é preciso perguntar ao WAHA. */
    private function numeroDe(string $chat, array $p): string
    {
        if (str_ends_with($chat, '@c.us') || str_ends_with($chat, '@s.whatsapp.net')) {
            return preg_replace('/\D/', '', explode('@', $chat)[0]) ?? '';
        }
        foreach ([$p['_data']['key']['remoteJidAlt'] ?? null, $p['_data']['key']['senderPn'] ?? null] as $alt) {
            if (is_string($alt) && preg_match('/^(\d+)@/', $alt, $m)) {
                return $m[1];
            }
        }
        if (str_ends_with($chat, '@lid')) {
            try {
                $r = $this->cliente()->request('GET', $this->url() . '/api/' . rawurlencode($this->sessao()) . '/lids/' . rawurlencode($chat), [
                    'headers' => $this->cabecalhos(),
                ]);
                $j = json_decode((string) $r->getBody(), true);
                if (is_array($j) && preg_match('/^(\d+)@/', (string) ($j['pn'] ?? ''), $m)) {
                    return $m[1];
                }
            } catch (\Throwable $e) {
                App::log('whatsapp', 'Não foi possível converter LID em número: ' . $e->getMessage());
            }
        }
        return '';
    }

    public function baixarMidia(MensagemRecebida $m): array
    {
        if (!$m->midiaRef) {
            throw new \RuntimeException('O WAHA não baixou a mídia (verifique WHATSAPP_DOWNLOAD_MEDIA)');
        }
        // A URL vem com o endereço público do WAHA; buscamos pela rede interna
        $caminho = parse_url($m->midiaRef, PHP_URL_PATH) . (($q = parse_url($m->midiaRef, PHP_URL_QUERY)) ? "?$q" : '');
        $r = $this->cliente()->request('GET', $this->url() . $caminho, ['headers' => $this->cabecalhos()]);
        return ['conteudo' => (string) $r->getBody(), 'mime' => $m->mime ?: $r->getHeaderLine('Content-Type')];
    }

    /**
     * Cria (ou atualiza) a sessão do número do ERP com o webhook assinado por HMAC e a inicia.
     * POST /api/sessions | PUT /api/sessions/{s} e POST /api/sessions/{s}/start (idempotente).
     */
    public function conectar(string $webhookUrl): void
    {
        $hmac = Cofre::ler('waha_hmac_key');
        if (!$hmac) {
            throw new \RuntimeException('Cadastre a chave HMAC do WAHA em Configurações antes de conectar.');
        }
        $config = ['webhooks' => [[
            'url' => $webhookUrl,
            'events' => ['message'],
            'hmac' => ['key' => $hmac],
            'retries' => ['policy' => 'exponential', 'delaySeconds' => 2, 'attempts' => 10],
        ]]];
        $s = rawurlencode($this->sessao());
        $existe = $this->cliente()->request('GET', $this->url() . "/api/sessions/$s", ['headers' => $this->cabecalhos(), 'http_errors' => false]);
        if ($existe->getStatusCode() === 404) {
            $this->cliente()->request('POST', $this->url() . '/api/sessions', [
                'headers' => $this->cabecalhos(), 'json' => ['name' => $this->sessao(), 'start' => false, 'config' => $config],
            ]);
        } else {
            $this->cliente()->request('PUT', $this->url() . "/api/sessions/$s", [
                'headers' => $this->cabecalhos(), 'json' => ['name' => $this->sessao(), 'config' => $config],
            ]);
        }
        $this->cliente()->request('POST', $this->url() . "/api/sessions/$s/start", ['headers' => $this->cabecalhos()]);
    }

    /** Situação da sessão: STOPPED, STARTING, SCAN_QR_CODE, WORKING, FAILED ou NAO_EXISTE. */
    public function situacao(): array
    {
        $r = $this->cliente()->request('GET', $this->url() . '/api/sessions/' . rawurlencode($this->sessao()), [
            'headers' => $this->cabecalhos(), 'http_errors' => false, 'timeout' => 5,
        ]);
        if ($r->getStatusCode() === 404) {
            return ['status' => 'NAO_EXISTE', 'numero' => null];
        }
        if ($r->getStatusCode() >= 400) {
            throw new \RuntimeException('WAHA respondeu HTTP ' . $r->getStatusCode() . ' (confira a chave da API)');
        }
        $j = json_decode((string) $r->getBody(), true) ?: [];
        $id = $j['me']['id'] ?? null;
        return ['status' => (string) ($j['status'] ?? 'DESCONHECIDO'), 'numero' => $id ? preg_replace('/@.*/', '', (string) $id) : null];
    }

    /** QR Code para parear o celular (PNG em base64). GET /api/{s}/auth/qr com Accept: application/json. */
    public function qrCode(): ?string
    {
        $r = $this->cliente()->request('GET', $this->url() . '/api/' . rawurlencode($this->sessao()) . '/auth/qr', [
            'headers' => $this->cabecalhos() + ['Accept' => 'application/json'], 'http_errors' => false, 'timeout' => 10,
        ]);
        if ($r->getStatusCode() !== 200) {
            return null;
        }
        $j = json_decode((string) $r->getBody(), true);
        return isset($j['data']) && is_string($j['data']) ? $j['data'] : null;
    }

    public function enviarTexto(string $chatId, string $texto): void
    {
        $this->cliente()->request('POST', $this->url() . '/api/sendText', [
            'headers' => $this->cabecalhos(),
            'json' => ['session' => $this->sessao(), 'chatId' => $chatId, 'text' => $texto],
        ]);
    }
}
