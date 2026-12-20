<?php

declare(strict_types=1);

namespace Erp\Fiscal;

use NFePHP\Common\Certificate;

/** Acesso ao web service NFeDistribuicaoDFe (Ambiente Nacional). */
interface ClienteDistDFe
{
    /** @return string XML de retorno (retDistDFeInt) */
    public function porNsu(Certificate $cert, string $documento, string $uf, int $ambiente, int $ultNsu): string;

    public function porChave(Certificate $cert, string $documento, string $uf, int $ambiente, string $chave): string;
}
