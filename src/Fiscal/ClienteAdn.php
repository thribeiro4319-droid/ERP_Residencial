<?php

declare(strict_types=1);

namespace Erp\Fiscal;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use NFePHP\Common\Certificate;

/**
 * API do Ambiente de Dados Nacional (ADN) da NFS-e, módulo Contribuintes:
 *   GET {base}/DFe/{ultimoNSU}  — autenticação por certificado ICP-Brasil (TLS mútuo).
 * Produção:          https://adn.nfse.gov.br/contribuintes
 * Produção restrita: https://adn.producaorestrita.nfse.gov.br/contribuintes
 * Resposta: JSON com StatusProcessamento, LoteDFe[] (NSU, ChaveAcesso, TipoDocumento, TipoEvento,
 * ArquivoXml em gzip+base64, DataHoraGeracao) e Erros[].
 */
class ClienteAdn
{
    public const BASE = [
        1 => 'https://adn.nfse.gov.br/contribuintes',
        2 => 'https://adn.producaorestrita.nfse.gov.br/contribuintes',
    ];

    public function __construct(private readonly ?ClientInterface $http = null)
    {
    }

    /** @return array{status:string,documentos:list<array{nsu:int,chave:?string,tipo:?string,tipo_evento:?string,xml:string}>,erros:list<string>,http:int} */
    public function porNsu(Certificate $cert, int $ambiente, int $ultNsu): array
    {
        [$certFile, $keyFile] = $this->arquivosTemporarios($cert);
        try {
            $http = $this->http ?? new Client(['timeout' => 60, 'connect_timeout' => 15]);
            try {
                $resp = $http->request('GET', self::BASE[$ambiente] . '/DFe/' . $ultNsu, [
                    'cert' => $certFile,
                    'ssl_key' => $keyFile,
                    'headers' => ['Accept' => 'application/json'],
                    'http_errors' => false,
                ]);
            } catch (RequestException $e) {
                throw new \RuntimeException('Falha de conexão com o ADN: ' . $e->getMessage(), 0, $e);
            }
            $codigo = $resp->getStatusCode();
            $json = json_decode((string) $resp->getBody(), true);
            if (!is_array($json)) {
                if ($codigo === 404) {
                    return ['status' => 'NENHUM_DOCUMENTO_LOCALIZADO', 'documentos' => [], 'erros' => [], 'http' => 404];
                }
                throw new \RuntimeException("ADN respondeu HTTP $codigo sem JSON");
            }
            $json = self::chavesMinusculas($json);
            $docs = [];
            foreach ($json['lotedfe'] ?? [] as $d) {
                $xml = isset($d['arquivoxml']) ? gzdecode((string) base64_decode((string) $d['arquivoxml'])) : false;
                if ($xml === false) {
                    continue;
                }
                $docs[] = [
                    'nsu' => (int) ($d['nsu'] ?? 0),
                    'chave' => $d['chaveacesso'] ?? null,
                    'tipo' => $d['tipodocumento'] ?? null,
                    'tipo_evento' => $d['tipoevento'] ?? null,
                    'xml' => $xml,
                ];
            }
            $erros = [];
            foreach ($json['erros'] ?? [] as $e) {
                $erros[] = is_array($e) ? trim(($e['codigo'] ?? '') . ' ' . ($e['descricao'] ?? json_encode($e))) : (string) $e;
            }
            if ($codigo >= 500 || ($codigo >= 400 && $codigo !== 404 && !$docs)) {
                throw new \RuntimeException("ADN respondeu HTTP $codigo: " . implode('; ', $erros));
            }
            return ['status' => (string) ($json['statusprocessamento'] ?? ''), 'documentos' => $docs, 'erros' => $erros, 'http' => $codigo];
        } finally {
            @unlink($certFile);
            @unlink($keyFile);
        }
    }

    /** @return array{0:string,1:string} */
    private function arquivosTemporarios(Certificate $cert): array
    {
        $dir = sys_get_temp_dir();
        $c = tempnam($dir, 'adnc');
        $k = tempnam($dir, 'adnk');
        chmod($c, 0600);
        chmod($k, 0600);
        file_put_contents($c, (string) $cert);           // certificado público + cadeia (PEM)
        file_put_contents($k, (string) $cert->privateKey); // chave privada (PEM), apagada no finally
        return [$c, $k];
    }

    private static function chavesMinusculas(array $a): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $out[is_string($k) ? strtolower($k) : $k] = is_array($v) ? self::chavesMinusculas($v) : $v;
        }
        return $out;
    }
}
