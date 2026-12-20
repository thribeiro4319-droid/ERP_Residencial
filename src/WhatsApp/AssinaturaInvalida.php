<?php

declare(strict_types=1);

namespace Erp\WhatsApp;

final class AssinaturaInvalida extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Assinatura do webhook inválida');
    }
}
