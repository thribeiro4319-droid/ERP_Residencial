<?php

declare(strict_types=1);

namespace Erp\Documentos;

/** Evento fiscal relevante para o ERP (hoje: cancelamento de NF-e ou NFS-e). */
final class Evento
{
    public function __construct(
        public readonly string $chave,
        public readonly string $tipo, // 'cancelamento'
        public readonly ?string $codigo = null,
    ) {
    }
}
