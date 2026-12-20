<?php

declare(strict_types=1);

namespace Erp\WhatsApp;

/** Mensagem recebida, no mesmo formato para qualquer provedor (WAHA ou Meta). */
final class MensagemRecebida
{
    public function __construct(
        public readonly string $provedor,
        public readonly string $id,
        public readonly string $chatId,      // para onde responder
        public readonly string $numero,      // só dígitos (DDI+DDD+número) ou '' se desconhecido
        public readonly string $tipo,        // text | image | document | outro
        public readonly ?string $texto = null,
        public readonly ?string $midiaRef = null, // URL (WAHA) ou id da mídia (Meta)
        public readonly ?string $mime = null,
        public readonly ?string $nomeArquivo = null,
    ) {
    }

    public function paraArray(): array
    {
        return get_object_vars($this);
    }

    public static function deArray(array $a): self
    {
        return new self($a['provedor'], $a['id'], $a['chatId'], $a['numero'], $a['tipo'], $a['texto'] ?? null,
            $a['midiaRef'] ?? null, $a['mime'] ?? null, $a['nomeArquivo'] ?? null);
    }
}
