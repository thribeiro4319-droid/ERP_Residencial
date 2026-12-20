<?php

declare(strict_types=1);

namespace Erp;

/** Dados extraídos de uma NF-e, NFC-e, foto ou PDF. */
final class Nota
{
    public ?string $estabelecimento = null;
    public ?string $cnpj = null;
    public ?string $data = null;          // Y-m-d
    public ?float $valor = null;
    public ?string $chave = null;         // 44 dígitos
    public ?string $categoria = null;     // nome sugerido
    public ?string $descricao = null;
    public ?string $url = null;           // URL do QR Code
    /** @var list<array{descricao:string,quantidade:?float,valor_unitario:?float,valor_total:?float}> */
    public array $itens = [];

    public function modelo(): ?string
    {
        return $this->chave ? substr($this->chave, 20, 2) : null;
    }

    public function completa(): bool
    {
        return $this->valor !== null && $this->valor > 0 && $this->data !== null;
    }

    /** Copia para esta nota os campos que ela ainda não tem. */
    public function completarCom(Nota $outra): void
    {
        foreach (['estabelecimento', 'cnpj', 'data', 'valor', 'chave', 'categoria', 'descricao', 'url'] as $campo) {
            if ($this->$campo === null && $outra->$campo !== null) {
                $this->$campo = $outra->$campo;
            }
        }
        if ($this->itens === [] && $outra->itens !== []) {
            $this->itens = $outra->itens;
        }
    }
}
