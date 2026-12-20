<?php

declare(strict_types=1);

namespace Erp;

use Anthropic\Client;

/** Lê foto ou PDF de cupom/nota com o Claude e devolve os dados estruturados. */
final class LeitorIA
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'e_documento_fiscal' => ['type' => 'boolean', 'description' => 'true se a imagem for cupom, nota fiscal ou recibo de compra'],
            'estabelecimento' => ['type' => ['string', 'null']],
            'cnpj' => ['type' => ['string', 'null'], 'description' => 'CNPJ do emitente, só dígitos'],
            'data' => ['type' => ['string', 'null'], 'description' => 'data de emissão no formato AAAA-MM-DD'],
            'valor_total' => ['type' => ['number', 'null'], 'description' => 'valor total pago em reais'],
            'chave_acesso' => ['type' => ['string', 'null'], 'description' => 'chave de acesso de 44 dígitos, se visível'],
            'categoria' => ['type' => 'string'],
            'itens' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'descricao' => ['type' => 'string'],
                        'quantidade' => ['type' => ['number', 'null']],
                        'valor_unitario' => ['type' => ['number', 'null']],
                        'valor_total' => ['type' => ['number', 'null']],
                    ],
                    'required' => ['descricao', 'quantidade', 'valor_unitario', 'valor_total'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'required' => ['e_documento_fiscal', 'estabelecimento', 'cnpj', 'data', 'valor_total', 'chave_acesso', 'categoria', 'itens'],
        'additionalProperties' => false,
    ];

    public static function disponivel(): bool
    {
        return (App::config('ia')['anthropic_api_key'] ?? '') !== '';
    }

    /**
     * @param list<string> $categorias nomes das categorias cadastradas
     */
    public static function ler(string $conteudo, string $mime, array $categorias): ?Nota
    {
        if (!self::disponivel()) {
            return null;
        }
        $cfg = App::config('ia');
        $client = new Client(apiKey: $cfg['anthropic_api_key']);

        $bloco = $mime === 'application/pdf'
            ? ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode($conteudo)]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => self::mimeImagem($mime), 'data' => base64_encode($conteudo)]];

        $instrucao = "Este arquivo foi enviado por uma família para controlar os gastos da casa. "
            . "Extraia os dados do cupom fiscal, nota fiscal ou recibo. Use valores em reais com ponto decimal. "
            . "Em 'categoria', escolha exatamente uma destas: " . implode(', ', $categorias) . ". "
            . "Se algum campo não estiver legível, devolva null em vez de adivinhar.";

        try {
            $resp = $client->beta->messages->create(
                model: $cfg['modelo'] ?? 'claude-opus-5-5',
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => [$bloco, ['type' => 'text', 'text' => $instrucao]]]],
                outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => self::SCHEMA]],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
            App::log('ia', 'Erro da API (' . $e->getType() . '): ' . $e->getMessage());
            return null;
        } catch (\Throwable $e) {
            App::log('ia', 'Falha ao chamar a API: ' . $e->getMessage());
            return null;
        }

        if ($resp->stopReason === 'refusal') {
            App::log('ia', 'Leitura recusada pelo modelo');
            return null;
        }

        $json = null;
        foreach ($resp->content as $b) {
            if ($b->type === 'text') {
                $json = json_decode($b->text, true);
                break;
            }
        }
        if (!is_array($json) || empty($json['e_documento_fiscal'])) {
            return null;
        }

        $nota = new Nota();
        $nota->estabelecimento = $json['estabelecimento'] ?: null;
        $nota->cnpj = $json['cnpj'] ? Util::soDigitos($json['cnpj']) : null;
        $nota->data = Util::data($json['data'] ?? null);
        $nota->valor = isset($json['valor_total']) ? (float) $json['valor_total'] : null;
        $chave = Util::soDigitos($json['chave_acesso'] ?? '');
        $nota->chave = Util::chaveValida($chave) ? $chave : null;
        $nota->categoria = $json['categoria'] ?? null;
        foreach ($json['itens'] ?? [] as $i) {
            $nota->itens[] = [
                'descricao' => (string) $i['descricao'],
                'quantidade' => $i['quantidade'] ?? null,
                'valor_unitario' => $i['valor_unitario'] ?? null,
                'valor_total' => $i['valor_total'] ?? null,
            ];
        }
        return $nota;
    }

    private static function mimeImagem(string $mime): string
    {
        return in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true) ? $mime : 'image/jpeg';
    }
}
