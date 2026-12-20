<?php

declare(strict_types=1);

namespace Erp;

use DOMDocument;
use DOMXPath;

/** Lê XML de NF-e/NFC-e (nfeProc ou NFe) e resumos resNFe da SEFAZ. */
final class LeitorXml
{
    public static function ler(string $xml): ?Nota
    {
        $dom = new DOMDocument();
        if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) {
            return null;
        }
        $xp = new DOMXPath($dom);
        $v = static fn (string $q): ?string => ($n = $xp->query($q)) && $n->length ? trim($n->item(0)->textContent) : null;

        $nota = new Nota();

        // Resumo devolvido pela distribuição DF-e
        if ($v('//*[local-name()="resNFe"]/*[local-name()="chNFe"]') !== null) {
            $nota->chave = $v('//*[local-name()="resNFe"]/*[local-name()="chNFe"]');
            $nota->estabelecimento = $v('//*[local-name()="resNFe"]/*[local-name()="xNome"]');
            $nota->cnpj = $v('//*[local-name()="resNFe"]/*[local-name()="CNPJ"]');
            $nota->data = Util::data($v('//*[local-name()="resNFe"]/*[local-name()="dhEmi"]'));
            $nota->valor = Util::numero($v('//*[local-name()="resNFe"]/*[local-name()="vNF"]'));
            return $nota;
        }

        $inf = $xp->query('//*[local-name()="infNFe"]');
        if (!$inf || $inf->length === 0) {
            return null;
        }
        $id = $inf->item(0)->attributes?->getNamedItem('Id')?->nodeValue;
        $nota->chave = $id ? Util::soDigitos($id) : null;
        $nota->estabelecimento = $v('//*[local-name()="emit"]/*[local-name()="xFant"]')
            ?? $v('//*[local-name()="emit"]/*[local-name()="xNome"]');
        $nota->cnpj = $v('//*[local-name()="emit"]/*[local-name()="CNPJ"]');
        $nota->data = Util::data($v('//*[local-name()="ide"]/*[local-name()="dhEmi"]') ?? $v('//*[local-name()="ide"]/*[local-name()="dEmi"]'));
        $nota->valor = Util::numero($v('//*[local-name()="ICMSTot"]/*[local-name()="vNF"]'));

        foreach ($xp->query('//*[local-name()="det"]/*[local-name()="prod"]') ?: [] as $prod) {
            $p = static fn (string $tag): ?string => ($n = $xp->query("*[local-name()=\"$tag\"]", $prod)) && $n->length ? $n->item(0)->textContent : null;
            $nota->itens[] = [
                'descricao' => (string) $p('xProd'),
                'quantidade' => Util::numero($p('qCom')),
                'valor_unitario' => Util::numero($p('vUnCom')),
                'valor_total' => Util::numero($p('vProd')),
            ];
        }
        return $nota;
    }
}
