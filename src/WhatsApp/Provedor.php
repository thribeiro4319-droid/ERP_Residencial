<?php

declare(strict_types=1);

namespace Erp\WhatsApp;

interface Provedor
{
    public function nome(): string;

    /** @param array<string,string> $cabecalhos nomes em minúsculas */
    public function assinaturaValida(string $corpo, array $cabecalhos): bool;

    /** @return list<MensagemRecebida> */
    public function mensagens(array $payload): array;

    /** @return array{conteudo:string,mime:string} */
    public function baixarMidia(MensagemRecebida $m): array;

    public function enviarTexto(string $chatId, string $texto): void;
}
