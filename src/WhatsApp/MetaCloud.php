<?php

declare(strict_types=1);

namespace Erp\WhatsApp;

use Erp\Core\App;
use Erp\Core\Cofre;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/** WhatsApp Business Cloud API (Meta) — alternativa ao WAHA. */
final class MetaCloud implements Provedor
{
    public function __construct(private readonly ?ClientInterface $http = null)
    {
    }

    public function nome(): string
    {
        return 'meta';
    }

    private function base(): string
    {
        return 'https://graph.facebook.com/' . App::opcao('meta_graph_versao', 'v23.0');
    }

    private function cliente(): ClientInterface
    {
        return $this->http ?? new Client(['timeout' => 30]);
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer ' . Cofre::ler('meta_access_token')];
    }

    public function assinaturaValida(string $corpo, array $cabecalhos): bool
    {
        $segredo = Cofre::ler('meta_app_secret');
        $h = $cabecalhos['x-hub-signature-256'] ?? '';
        return $segredo && str_starts_with($h, 'sha256=') && hash_equals('sha256=' . hash_hmac('sha256', $corpo, $segredo), $h);
    }

    public function mensagens(array $payload): array
    {
        $out = [];
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                foreach ($change['value']['messages'] ?? [] as $msg) {
                    $de = preg_replace('/\D/', '', (string) ($msg['from'] ?? '')) ?? '';
                    $tipo = $msg['type'] ?? 'outro';
                    $midia = in_array($tipo, ['image', 'document'], true) ? $msg[$tipo] : null;
                    $out[] = new MensagemRecebida(
                        'meta', (string) ($msg['id'] ?? uniqid('meta', true)), $de, $de,
                        in_array($tipo, ['text', 'image', 'document'], true) ? $tipo : 'outro',
                        $tipo === 'text' ? ($msg['text']['body'] ?? '') : ($midia['caption'] ?? null),
                        $midia['id'] ?? null, $midia['mime_type'] ?? null, $midia['filename'] ?? null,
                    );
                }
            }
        }
        return $out;
    }

    public function baixarMidia(MensagemRecebida $m): array
    {
        $info = json_decode((string) $this->cliente()->request('GET', $this->base() . '/' . rawurlencode((string) $m->midiaRef), ['headers' => $this->auth()])->getBody(), true);
        if (empty($info['url'])) {
            throw new \RuntimeException('A Meta não devolveu a URL da mídia');
        }
        $r = $this->cliente()->request('GET', $info['url'], ['headers' => $this->auth()]);
        return ['conteudo' => (string) $r->getBody(), 'mime' => $info['mime_type'] ?? $r->getHeaderLine('Content-Type')];
    }

    public function enviarTexto(string $chatId, string $texto): void
    {
        $this->cliente()->request('POST', $this->base() . '/' . App::opcao('meta_phone_number_id') . '/messages', [
            'headers' => $this->auth(),
            'json' => ['messaging_product' => 'whatsapp', 'to' => $chatId, 'type' => 'text', 'text' => ['body' => $texto]],
        ]);
    }
}
