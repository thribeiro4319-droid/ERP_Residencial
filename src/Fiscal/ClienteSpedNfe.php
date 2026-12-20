<?php

declare(strict_types=1);

namespace Erp\Fiscal;

use NFePHP\Common\Certificate;

/** Implementação real com a biblioteca sped-nfe (SOAP + certificado A1). */
final class ClienteSpedNfe implements ClienteDistDFe
{
    private function tools(Certificate $cert, string $documento, string $uf, int $ambiente): SefazTools
    {
        $config = json_encode([
            'atualizacao' => date('Y-m-d H:i:s'),
            'tpAmb' => $ambiente,
            'razaosocial' => (string) ($cert->getCompanyName() ?: 'Titular'),
            'cnpj' => $documento,
            'siglaUF' => strtoupper($uf),
            'schemes' => 'PL_009_V4',
            'versao' => '4.00',
        ]);
        $tools = new SefazTools((string) $config, $cert, $documento);
        $tools->model(55);
        return $tools;
    }

    public function porNsu(Certificate $cert, string $documento, string $uf, int $ambiente, int $ultNsu): string
    {
        return $this->tools($cert, $documento, $uf, $ambiente)->sefazDistDFe($ultNsu);
    }

    public function porChave(Certificate $cert, string $documento, string $uf, int $ambiente, string $chave): string
    {
        return $this->tools($cert, $documento, $uf, $ambiente)->sefazDistDFe(0, 0, $chave);
    }
}
