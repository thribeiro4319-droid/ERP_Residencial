<?php

declare(strict_types=1);

namespace Erp\Documentos;

/** Dados extraídos de um documento (NF-e, NFC-e, NFS-e, foto, PDF ou comprovante). */
final class Nota
{
    public string $tipoLancamento = 'despesa'; // despesa | receita
    public ?string $tipoDocumento = null;      // nfe, nfce, nfse, resumo, comprovante, recibo
    public ?string $estabelecimento = null;
    public ?string $cnpj = null;
    public ?string $data = null;               // Y-m-d
    public ?float $valor = null;
    public ?string $chave = null;              // 44 dígitos (NF-e/NFC-e) ou 50 (NFS-e)
    public ?string $categoria = null;          // nome sugerido
    public ?string $descricao = null;
    public ?string $formaPagamento = null;
    public int $parcelas = 1;
    public ?string $url = null;
    public ?string $destinatarioDoc = null;    // CPF/CNPJ do destinatário/tomador
    public ?string $destinatarioNome = null;
    public ?string $emitenteDoc = null;        // CPF/CNPJ do emitente/prestador
    public string $fonte = 'desconhecida';     // xml, portal, ia, sefaz, adn, texto
    /** @var list<array{descricao:string,quantidade:?float,valor_unitario:?float,valor_total:?float}> */
    public array $itens = [];

    public function modelo(): ?string
    {
        if ($this->chave === null) {
            return null;
        }
        return strlen($this->chave) === 44 ? substr($this->chave, 20, 2) : 'SE';
    }

    public function completa(): bool
    {
        return $this->valor !== null && $this->valor > 0 && $this->data !== null;
    }

    public function completarCom(Nota $outra): void
    {
        foreach (['estabelecimento', 'cnpj', 'data', 'valor', 'chave', 'categoria', 'descricao', 'url', 'formaPagamento', 'destinatarioDoc', 'tipoDocumento'] as $campo) {
            if ($this->$campo === null && $outra->$campo !== null) {
                $this->$campo = $outra->$campo;
            }
        }
        if ($this->itens === [] && $outra->itens !== []) {
            $this->itens = $outra->itens;
        }
        if ($this->parcelas === 1 && $outra->parcelas > 1) {
            $this->parcelas = $outra->parcelas;
        }
    }
}
