<?php

declare(strict_types=1);

namespace Erp\Fiscal;

use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Documentos\Evento;
use Erp\Documentos\LeitorXml;
use Erp\Documentos\Nota;
use Erp\Documentos\Repositorio;
use Erp\Financeiro\Lancamentos;

/**
 * NFS-e Nacional: baixa do ADN as notas de serviço em que o CPF do morador aparece.
 * - morador como tomador  -> despesa;
 * - morador como prestador -> receita;
 * - evento de cancelamento -> cancela o lançamento.
 * Sem documentos novos: aguarda 1 hora (regra do ADN).
 */
final class DistribuicaoNFSe
{
    private const MAX_LOTES = 20;
    private const UMA_HORA = 3700;

    public function __construct(private readonly ClienteAdn $cliente = new ClienteAdn())
    {
    }

    /** @return array{status:string,novos:int,cancelados:int} */
    public function sincronizar(int $moradorId, int $ambiente): array
    {
        $ctl = ControleNsu::obter($moradorId, 'nfse', $ambiente);
        if (ControleNsu::bloqueado($ctl)) {
            return ['status' => 'Aguardando até ' . $ctl['bloqueado_ate'], 'novos' => 0, 'cancelados' => 0];
        }
        $cert = Certificados::ativoDoMorador($moradorId);
        if (!$cert) {
            return ['status' => 'Sem certificado ativo', 'novos' => 0, 'cancelados' => 0];
        }

        $ultNsu = (int) $ctl['ult_nsu'];
        $novos = $cancelados = 0;
        $status = '';
        $esperar = null;
        try {
            for ($i = 0; $i < self::MAX_LOTES; $i++) {
                $r = $this->cliente->porNsu($cert['certificado'], $ambiente, $ultNsu);
                $status = $r['status'] . ($r['erros'] ? ' (' . implode('; ', $r['erros']) . ')' : '');
                if (!$r['documentos']) {
                    $esperar = self::UMA_HORA;
                    break;
                }
                foreach ($r['documentos'] as $d) {
                    [$n, $c] = $this->processar($d, $moradorId, $cert['documento']);
                    $novos += $n;
                    $cancelados += $c;
                    $ultNsu = max($ultNsu, $d['nsu']);
                }
            }
            ControleNsu::sucesso($moradorId, 'nfse', $ambiente, $ultNsu, $ultNsu, $esperar, "$status | $novos nova(s)");
        } catch (\Throwable $e) {
            ControleNsu::salvarPosicao($moradorId, 'nfse', $ambiente, $ultNsu, $ultNsu);
            ControleNsu::falha($moradorId, 'nfse', $ambiente, $e->getMessage());
            App::log('adn', "Morador $moradorId: " . $e->getMessage());
            throw $e;
        }
        if ($novos || $cancelados) {
            Auditoria::registrar('adn_sincronizado', 'moradores', $moradorId, ['ambiente' => $ambiente, 'novos' => $novos, 'cancelados' => $cancelados, 'ult_nsu' => $ultNsu]);
        }
        return ['status' => $status, 'novos' => $novos, 'cancelados' => $cancelados];
    }

    /** @return array{0:int,1:int} */
    private function processar(array $d, int $moradorId, string $docMorador): array
    {
        $lido = LeitorXml::ler($d['xml']);
        $tipo = $lido instanceof Evento ? 'evento' : 'nfse';
        $chave = $d['chave'] ?? ($lido instanceof Nota || $lido instanceof Evento ? $lido->chave : null);
        $doc = Repositorio::guardar($d['xml'], 'adn', $tipo, 'application/xml', 'NSU ' . $d['nsu'], $moradorId, $chave);

        if ($lido instanceof Evento) {
            return [0, $lido->tipo === 'cancelamento' && Lancamentos::cancelarPorChave($lido->chave, 'NFS-e cancelada') > 0 ? 1 : 0];
        }
        if ($lido instanceof Nota) {
            $lido->chave ??= $chave;
            // Morador como prestador do serviço: é dinheiro que entra
            if ($lido->emitenteDoc === $docMorador) {
                $lido->tipoLancamento = 'receita';
                $lido->estabelecimento = $lido->destinatarioNome ?? $lido->estabelecimento;
            }
            $r = Lancamentos::registrarNota($lido, 'adn', $moradorId, $doc['id']);
            return [$r['novo'] ? 1 : 0, 0];
        }
        return [0, 0];
    }
}
