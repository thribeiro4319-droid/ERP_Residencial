<?php

declare(strict_types=1);

namespace Erp\Documentos;

use DOMDocument;
use DOMXPath;
use Erp\Core\Util;

/**
 * Lê XMLs fiscais oficiais:
 *  - NF-e / NFC-e (nfeProc, NFe) e resumo resNFe da distribuição DF-e;
 *  - NFS-e do padrão nacional (NFSe/infNFSe);
 *  - eventos de cancelamento (procEventoNFe, resEvento, eventos de NFS-e).
 */
final class LeitorXml
{
    public static function dom(string $xml): ?DOMXPath
    {
        $dom = new DOMDocument();
        if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) {
            return null;
        }
        return new DOMXPath($dom);
    }

    private static function v(DOMXPath $xp, string $caminho, $ctx = null): ?string
    {
        // caminho no formato "a/b/c" com nomes locais
        $q = '//' . implode('/', array_map(static fn ($p) => '*[local-name()="' . $p . '"]', explode('/', $caminho)));
        if ($ctx !== null) {
            $q = '.' . $q;
        }
        $n = $xp->query($q, $ctx);
        return $n && $n->length ? trim($n->item(0)->textContent) : null;
    }

    public static function ler(string $xml): Nota|Evento|null
    {
        $xp = self::dom($xml);
        if ($xp === null) {
            return null;
        }
        if ($ev = self::evento($xp)) {
            return $ev;
        }
        if (self::v($xp, 'infNFSe') !== null || self::v($xp, 'NFSe') !== null) {
            return self::nfse($xp);
        }
        if (self::v($xp, 'resNFe/chNFe') !== null) {
            return self::resumo($xp);
        }
        if (($xp->query('//*[local-name()="infNFe"]')?->length ?? 0) > 0) {
            return self::nfe($xp);
        }
        return null;
    }

    private static function evento(DOMXPath $xp): ?Evento
    {
        // NF-e: evento 110111 = cancelamento; 110112 = cancelamento por substituição (NFC-e)
        $tp = self::v($xp, 'infEvento/tpEvento') ?? self::v($xp, 'resEvento/tpEvento');
        $ch = self::v($xp, 'infEvento/chNFe') ?? self::v($xp, 'resEvento/chNFe');
        if ($tp !== null && $ch !== null) {
            return in_array($tp, ['110111', '110112'], true) ? new Evento($ch, 'cancelamento', $tp) : new Evento($ch, 'outro', $tp);
        }
        // NFS-e nacional: e101101 = cancelamento; e105102 = cancelamento por substituição
        $chNfse = self::v($xp, 'infPedReg/chNFSe');
        if ($chNfse !== null) {
            $cancel = ($xp->query('//*[local-name()="e101101" or local-name()="e105102"]')?->length ?? 0) > 0;
            return new Evento($chNfse, $cancel ? 'cancelamento' : 'outro');
        }
        return null;
    }

    private static function resumo(DOMXPath $xp): Nota
    {
        $n = new Nota();
        $n->fonte = 'sefaz';
        $n->tipoDocumento = 'resumo';
        $n->chave = self::v($xp, 'resNFe/chNFe');
        $n->estabelecimento = self::v($xp, 'resNFe/xNome');
        $n->cnpj = self::v($xp, 'resNFe/CNPJ');
        $n->data = Util::data(self::v($xp, 'resNFe/dhEmi'));
        $n->valor = Util::numero(self::v($xp, 'resNFe/vNF'));
        // tpNF 0 = entrada (ex.: devolução emitida pela loja); continua sendo despesa do ponto de vista da família
        return $n;
    }

    private static function nfe(DOMXPath $xp): Nota
    {
        $n = new Nota();
        $n->fonte = 'xml';
        $inf = $xp->query('//*[local-name()="infNFe"]')->item(0);
        $id = $inf?->attributes?->getNamedItem('Id')?->nodeValue;
        $n->chave = $id ? Util::soDigitos($id) : null;
        $n->tipoDocumento = self::v($xp, 'ide/mod') === '65' ? 'nfce' : 'nfe';
        $n->estabelecimento = self::v($xp, 'emit/xFant') ?? self::v($xp, 'emit/xNome');
        $n->cnpj = self::v($xp, 'emit/CNPJ');
        $n->emitenteDoc = $n->cnpj ?? self::v($xp, 'emit/CPF');
        $n->destinatarioDoc = self::v($xp, 'dest/CPF') ?? self::v($xp, 'dest/CNPJ');
        $n->data = Util::data(self::v($xp, 'ide/dhEmi') ?? self::v($xp, 'ide/dEmi'));
        $n->valor = Util::numero(self::v($xp, 'ICMSTot/vNF'));
        $tPag = self::v($xp, 'detPag/tPag');
        $n->formaPagamento = match ($tPag) {
            '01' => 'dinheiro', '03' => 'credito', '04' => 'debito', '15' => 'boleto', '17' => 'pix', null => null, default => 'outro',
        };
        foreach ($xp->query('//*[local-name()="det"]/*[local-name()="prod"]') ?: [] as $prod) {
            $n->itens[] = [
                'descricao' => (string) self::v($xp, 'xProd', $prod),
                'quantidade' => Util::numero(self::v($xp, 'qCom', $prod)),
                'valor_unitario' => Util::numero(self::v($xp, 'vUnCom', $prod)),
                'valor_total' => Util::numero(self::v($xp, 'vProd', $prod)),
            ];
        }
        return $n;
    }

    private static function nfse(DOMXPath $xp): Nota
    {
        $n = new Nota();
        $n->fonte = 'xml';
        $n->tipoDocumento = 'nfse';
        $inf = $xp->query('//*[local-name()="infNFSe"]')->item(0);
        $id = $inf?->attributes?->getNamedItem('Id')?->nodeValue;
        $n->chave = $id ? (Util::soDigitos($id) ?: null) : null;
        $n->estabelecimento = self::v($xp, 'emit/xFant') ?? self::v($xp, 'emit/xNome') ?? self::v($xp, 'prest/xNome');
        $n->cnpj = self::v($xp, 'emit/CNPJ') ?? self::v($xp, 'prest/CNPJ');
        $n->emitenteDoc = $n->cnpj ?? self::v($xp, 'emit/CPF') ?? self::v($xp, 'prest/CPF');
        $n->destinatarioDoc = self::v($xp, 'toma/CPF') ?? self::v($xp, 'toma/CNPJ');
        $n->destinatarioNome = self::v($xp, 'toma/xNome');
        $n->data = Util::data(self::v($xp, 'infDPS/dhEmi') ?? self::v($xp, 'dhProc') ?? self::v($xp, 'dCompet'));
        $n->valor = Util::numero(self::v($xp, 'vServPrest/vServ') ?? self::v($xp, 'valores/vLiq'));
        $desc = self::v($xp, 'cServ/xDescServ');
        $n->descricao = $desc ? mb_substr($desc, 0, 250) : null;
        if ($desc) {
            $n->itens[] = ['descricao' => mb_substr($desc, 0, 250), 'quantidade' => 1.0, 'valor_unitario' => $n->valor, 'valor_total' => $n->valor];
        }
        return $n;
    }
}
