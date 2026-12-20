<?php

declare(strict_types=1);

namespace Erp\Fiscal;

use NFePHP\Common\Certificate;
use NFePHP\NFe\Tools;

/**
 * A biblioteca descobre se é CPF ou CNPJ lendo o certificado. Aqui fixamos
 * pelo documento configurado, para a consulta sempre sair como <CPF> no e-CPF.
 */
final class SefazTools extends Tools
{
    public function __construct(string $configJson, Certificate $certificate, string $documento)
    {
        parent::__construct($configJson, $certificate);
        $this->typePerson = strlen($documento) === 11 ? 'F' : 'J';
    }
}
