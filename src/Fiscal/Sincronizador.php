<?php

declare(strict_types=1);

namespace Erp\Fiscal;

use Erp\Core\App;

/** Roda a busca fiscal para cada morador que autorizou e tem certificado ativo. */
final class Sincronizador
{
    public function __construct(
        private readonly DistribuicaoNFe $nfe = new DistribuicaoNFe(),
        private readonly DistribuicaoNFSe $nfse = new DistribuicaoNFSe(),
    ) {
    }

    /** @return list<string> linhas de resumo */
    public function executar(): array
    {
        $ambiente = (int) App::opcao('fiscal_ambiente', '2');
        $nfseAtiva = App::opcao('nfse_ativa', '1') === '1';
        $moradores = App::db()->query('SELECT m.id, m.nome FROM moradores m
                                       JOIN certificados c ON c.morador_id = m.id AND c.ativo = 1
                                       WHERE m.ativo = 1 AND m.autoriza_busca_fiscal = 1 GROUP BY m.id, m.nome')->fetchAll();
        $log = [];
        foreach ($moradores as $m) {
            foreach (['nfe' => $this->nfe] + ($nfseAtiva ? ['nfse' => $this->nfse] : []) as $servico => $svc) {
                try {
                    $r = $svc->sincronizar((int) $m['id'], $ambiente);
                    $log[] = "{$m['nome']} / $servico: {$r['status']} ({$r['novos']} novas, {$r['cancelados']} canceladas)";
                } catch (\Throwable $e) {
                    $log[] = "{$m['nome']} / $servico: ERRO {$e->getMessage()}";
                }
            }
        }
        return $log;
    }
}
