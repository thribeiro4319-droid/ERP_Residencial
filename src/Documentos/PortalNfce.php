<?php

declare(strict_types=1);

namespace Erp\Documentos;

use Erp\Core\App;
use Erp\Core\Util;

use DOMDocument;
use DOMXPath;
use GuzzleHttp\Client;

/**
 * Consulta a página pública da NFC-e (a URL do QR Code do cupom) e lê
 * estabelecimento, itens e total. Funciona com o layout padrão usado pela
 * maioria das SEFAZ; quando o layout for diferente, devolve só a chave.
 */
final class PortalNfce
{
    private static ?\GuzzleHttp\ClientInterface $http = null;

    /** Permite injetar um cliente HTTP (testes). */
    public static function usarHttp(?\GuzzleHttp\ClientInterface $http): void
    {
        self::$http = $http;
    }

    public static function urlPermitida(string $url): bool
    {
        $partes = parse_url($url);
        $host = strtolower($partes['host'] ?? '');
        return in_array($partes['scheme'] ?? '', ['http', 'https'], true)
            && (str_ends_with($host, '.gov.br') || str_contains($host, 'fazenda') || str_contains($host, 'sefaz'));
    }

    public static function acharUrl(string $texto): ?string
    {
        if (preg_match('#https?://[^\s<>"\']+#i', $texto, $m) && self::urlPermitida($m[0])) {
            return $m[0];
        }
        return null;
    }

    public static function consultar(string $url): Nota
    {
        $nota = new Nota();
        $nota->url = $url;
        $nota->chave = Util::acharChave($url);
        if (!self::urlPermitida($url)) {
            return $nota;
        }

        try {
            $html = (string) (self::$http ?? new Client(['timeout' => 20, 'allow_redirects' => ['max' => 5]]))
                ->request('GET', $url, ['headers' => ['User-Agent' => 'Mozilla/5.0 (ERP Residencial)']])
                ->getBody();
        } catch (\Throwable $e) {
            App::log('nfce', "Falha ao consultar $url: " . $e->getMessage());
            return $nota;
        }

        $lida = self::lerHtml($html);
        $lida->url = $url;
        $lida->tipoDocumento = 'nfce';
        $lida->chave ??= $nota->chave;
        return $lida;
    }

    /** Lê o HTML da página de consulta da NFC-e. */
    public static function lerHtml(string $html): Nota
    {
        $nota = new Nota();
        $nota->fonte = 'portal';
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
        $xp = new DOMXPath($dom);
        $txt = static fn (string $q, $ctx = null): ?string => ($n = $xp->query($q, $ctx)) && $n->length
            ? trim(preg_replace('/\s+/', ' ', $n->item(0)->textContent) ?? '') : null;

        $nota->estabelecimento = $txt('//*[@id="u20"]') ?? $txt('//*[contains(@class,"txtTopo")]');
        $textoPagina = preg_replace('/\s+/', ' ', $dom->textContent) ?? '';
        if (preg_match('/CNPJ:?\s*([\d.\/-]{14,18})/', $textoPagina, $m)) {
            $nota->cnpj = Util::soDigitos($m[1]);
        }
        if (preg_match('/Emiss[ãa]o:?\s*(\d{2}\/\d{2}\/\d{4})/u', $textoPagina, $m)) {
            $nota->data = Util::data($m[1]);
        }
        $nota->chave ??= Util::acharChave((string) $txt('//*[contains(@class,"chave")]')) ?? Util::acharChave($textoPagina);

        foreach ($xp->query('//tr[starts-with(@id,"Item")]') ?: [] as $tr) {
            $desc = $txt('.//*[contains(@class,"txtTit")]', $tr);
            if (!$desc) {
                continue;
            }
            $nota->itens[] = [
                'descricao' => $desc,
                'quantidade' => Util::numero($txt('.//*[contains(@class,"Rqtd")]', $tr)),
                'valor_unitario' => Util::numero($txt('.//*[contains(@class,"RvlUnit")]', $tr)),
                'valor_total' => Util::numero($txt('.//*[contains(@class,"valor")]', $tr)),
            ];
        }

        // Total: "Valor a pagar R$" ou o último "totalNumb txtMax"
        $totais = $xp->query('//*[contains(@class,"totalNumb") and contains(@class,"txtMax")]');
        if ($totais && $totais->length) {
            $nota->valor = Util::numero($totais->item($totais->length - 1)->textContent);
        } elseif (preg_match('/Valor a pagar R\$:?\s*([\d.,]+)/u', $textoPagina, $m)) {
            $nota->valor = Util::numero($m[1]);
        }
        if ($nota->valor === null && $nota->itens) {
            $nota->valor = round(array_sum(array_column($nota->itens, 'valor_total')), 2);
        }
        return $nota;
    }
}
