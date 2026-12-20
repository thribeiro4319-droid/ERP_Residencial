<?php

declare(strict_types=1);

namespace Erp\Documentos;

use Anthropic\Client;
use Erp\Core\App;
use Erp\Core\Cofre;
use Erp\Core\Util;

/**
 * OCR + interpretação: lê foto, PDF ou comprovante com o Claude e devolve dados estruturados.
 * A chave da API fica no cofre (segredo "anthropic_api_key").
 */
final class LeitorIA
{
    /** @var (callable(string,string,array):?array)|null usado nos testes automatizados */
    private static $substituto = null;

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'e_documento_financeiro' => ['type' => 'boolean', 'description' => 'true para cupom, nota fiscal, recibo, boleto pago, comprovante de PIX/transferência ou contracheque'],
            'tipo_documento' => ['type' => 'string', 'enum' => ['nfe', 'nfce', 'nfse', 'cupom', 'recibo', 'comprovante', 'boleto', 'contracheque', 'outro']],
            'tipo_lancamento' => ['type' => 'string', 'enum' => ['despesa', 'receita'], 'description' => 'receita se a família RECEBEU o dinheiro'],
            'estabelecimento' => ['type' => ['string', 'null'], 'description' => 'quem recebeu o pagamento (ou quem pagou, se for receita)'],
            'cnpj' => ['type' => ['string', 'null'], 'description' => 'CNPJ do emitente, só dígitos'],
            'data' => ['type' => ['string', 'null'], 'description' => 'data da compra/pagamento no formato AAAA-MM-DD'],
            'valor_total' => ['type' => ['number', 'null'], 'description' => 'valor total em reais'],
            'chave_acesso' => ['type' => ['string', 'null'], 'description' => 'chave de acesso de 44 dígitos, se visível'],
            'forma_pagamento' => ['type' => ['string', 'null'], 'enum' => ['dinheiro', 'pix', 'debito', 'credito', 'boleto', 'transferencia', 'outro', null]],
            'parcelas' => ['type' => 'integer', 'description' => 'número de parcelas no cartão; 1 se à vista'],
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
        'required' => ['e_documento_financeiro', 'tipo_documento', 'tipo_lancamento', 'estabelecimento', 'cnpj', 'data', 'valor_total',
            'chave_acesso', 'forma_pagamento', 'parcelas', 'categoria', 'itens'],
        'additionalProperties' => false,
    ];

    public static function usarSubstituto(?callable $f): void
    {
        self::$substituto = $f;
    }

    public static function disponivel(): bool
    {
        return self::$substituto !== null || Cofre::existe('anthropic_api_key');
    }

    /** @param list<string> $categorias */
    public static function ler(string $conteudo, string $mime, array $categorias): ?Nota
    {
        if (!self::disponivel()) {
            return null;
        }
        $json = self::$substituto !== null
            ? (self::$substituto)($conteudo, $mime, $categorias)
            : self::chamarApi($conteudo, $mime, $categorias);
        return is_array($json) ? self::paraNota($json) : null;
    }

    private static function chamarApi(string $conteudo, string $mime, array $categorias): ?array
    {
        $client = new Client(apiKey: (string) Cofre::ler('anthropic_api_key'));
        $bloco = $mime === 'application/pdf'
            ? ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode($conteudo)]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => self::mimeImagem($mime), 'data' => base64_encode($conteudo)]];

        $instrucao = 'Este arquivo foi enviado por uma família brasileira para controlar as finanças da casa. '
            . 'Extraia os dados do documento (cupom fiscal, nota fiscal, recibo, comprovante de pagamento ou de recebimento). '
            . 'Use valores em reais com ponto decimal e datas no formato AAAA-MM-DD. '
            . 'Em "categoria", escolha exatamente uma destas: ' . implode(', ', $categorias) . '. '
            . 'Se algum campo não estiver legível, devolva null em vez de adivinhar.';

        for ($tentativa = 1; $tentativa <= 2; $tentativa++) {
            try {
                $resp = $client->beta->messages->create(
                    model: App::opcao('ia_modelo', 'claude-opus-5-5'),
                    maxTokens: 16000,
                    messages: [['role' => 'user', 'content' => [$bloco, ['type' => 'text', 'text' => $instrucao]]]],
                    outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => self::SCHEMA]],
                    fallbacks: 'default',
                    betas: ['server-side-fallback-2026-07-01'],
                );
                if ($resp->stopReason === 'refusal') {
                    App::log('ia', 'Leitura recusada pelo modelo');
                    return null;
                }
                foreach ($resp->content as $b) {
                    if ($b->type === 'text') {
                        return json_decode($b->text, true) ?: null;
                    }
                }
                return null;
            } catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
                App::log('ia', "Erro da API ({$e->getType()}), tentativa $tentativa: " . $e->getMessage());
            } catch (\Throwable $e) {
                App::log('ia', "Falha ao chamar a API, tentativa $tentativa: " . $e->getMessage());
            }
        }
        throw new \RuntimeException('Leitura por IA indisponível no momento');
    }

    private static function paraNota(array $json): ?Nota
    {
        if (empty($json['e_documento_financeiro'])) {
            return null;
        }
        $n = new Nota();
        $n->fonte = 'ia';
        $n->tipoDocumento = $json['tipo_documento'] ?? null;
        $n->tipoLancamento = ($json['tipo_lancamento'] ?? '') === 'receita' ? 'receita' : 'despesa';
        $n->estabelecimento = $json['estabelecimento'] ?: null;
        $n->cnpj = !empty($json['cnpj']) ? Util::soDigitos($json['cnpj']) : null;
        $n->data = Util::data($json['data'] ?? null);
        $n->valor = isset($json['valor_total']) ? round((float) $json['valor_total'], 2) : null;
        $chave = Util::soDigitos($json['chave_acesso'] ?? '');
        $n->chave = Util::chaveValida($chave) ? $chave : null;
        $n->formaPagamento = $json['forma_pagamento'] ?? null;
        $n->parcelas = max(1, min(48, (int) ($json['parcelas'] ?? 1)));
        $n->categoria = $json['categoria'] ?? null;
        foreach ($json['itens'] ?? [] as $i) {
            $n->itens[] = [
                'descricao' => (string) $i['descricao'],
                'quantidade' => $i['quantidade'] ?? null,
                'valor_unitario' => $i['valor_unitario'] ?? null,
                'valor_total' => $i['valor_total'] ?? null,
            ];
        }
        return $n;
    }

    private static function mimeImagem(string $mime): string
    {
        return in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true) ? $mime : 'image/jpeg';
    }
}
