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
 * NFeDistribuicaoDFe: baixa as NF-e (modelo 55) em que o CPF do morador é interessado.
 * Regras da SEFAZ respeitadas: cStat 137 (nada novo) ou fim da fila -> aguardar 1 hora;
 * cStat 656 (consumo indevido) -> aguardar 1 hora.
 */
final class DistribuicaoNFe
{
    private const MAX_LOTES = 20;
    private const UMA_HORA = 3700;

    public function __construct(private readonly ClienteDistDFe $cliente = new ClienteSpedNfe())
    {
    }

    /** @return array{status:string,novos:int,cancelados:int} */
    public function sincronizar(int $moradorId, int $ambiente): array
    {
        $ctl = ControleNsu::obter($moradorId, 'nfe', $ambiente);
        if (ControleNsu::bloqueado($ctl)) {
            return ['status' => 'Aguardando até ' . $ctl['bloqueado_ate'], 'novos' => 0, 'cancelados' => 0];
        }
        $cert = Certificados::ativoDoMorador($moradorId);
        if (!$cert) {
            return ['status' => 'Sem certificado ativo', 'novos' => 0, 'cancelados' => 0];
        }
        $uf = $this->ufDoMorador($moradorId);

        $ultNsu = (int) $ctl['ult_nsu'];
        $maxNsu = (int) $ctl['max_nsu'];
        $novos = $cancelados = 0;
        $status = '';
        $esperar = null;

        try {
            for ($lote = 0; $lote < self::MAX_LOTES; $lote++) {
                $xml = $this->cliente->porNsu($cert['certificado'], $cert['documento'], $uf, $ambiente, $ultNsu);
                $ret = self::retorno($xml);
                $cStat = (string) $ret->cStat;
                $status = "$cStat - " . $ret->xMotivo;

                if ($cStat === '656') {
                    $esperar = self::UMA_HORA;
                    break;
                }
                if ($cStat !== '138' && $cStat !== '137') {
                    throw new \RuntimeException("SEFAZ respondeu $status");
                }
                $ultNsu = (int) $ret->ultNSU;
                $maxNsu = (int) $ret->maxNSU;

                foreach ($ret->loteDistDFeInt->docZip ?? [] as $doc) {
                    [$n, $c] = $this->processarDoc((string) $doc, (string) $doc['schema'], $moradorId);
                    $novos += $n;
                    $cancelados += $c;
                }
                if ($cStat === '137' || $ultNsu >= $maxNsu) {
                    $esperar = self::UMA_HORA;
                    break;
                }
            }
            ControleNsu::sucesso($moradorId, 'nfe', $ambiente, $ultNsu, $maxNsu, $esperar, "$status | $novos nova(s)");
        } catch (\Throwable $e) {
            // Guarda o NSU já processado para não repetir e agenda nova tentativa
            ControleNsu::salvarPosicao($moradorId, 'nfe', $ambiente, $ultNsu, $maxNsu);
            ControleNsu::falha($moradorId, 'nfe', $ambiente, $e->getMessage());
            App::log('sefaz', "Morador $moradorId: " . $e->getMessage());
            throw $e;
        }
        if ($novos || $cancelados) {
            Auditoria::registrar('sefaz_sincronizada', 'moradores', $moradorId, ['ambiente' => $ambiente, 'novos' => $novos, 'cancelados' => $cancelados, 'ult_nsu' => $ultNsu]);
        }
        return ['status' => $status, 'novos' => $novos, 'cancelados' => $cancelados];
    }

    /** Busca uma NF-e específica pela chave (o morador precisa ser destinatário). */
    public function porChave(int $moradorId, int $ambiente, string $chave): ?Nota
    {
        $cert = Certificados::ativoDoMorador($moradorId);
        if (!$cert) {
            return null;
        }
        $ret = self::retorno($this->cliente->porChave($cert['certificado'], $cert['documento'], $this->ufDoMorador($moradorId), $ambiente, $chave));
        if ((string) $ret->cStat !== '138') {
            return null;
        }
        $melhor = null;
        foreach ($ret->loteDistDFeInt->docZip ?? [] as $doc) {
            $xml = gzdecode(base64_decode((string) $doc));
            $nota = $xml !== false ? LeitorXml::ler($xml) : null;
            if ($nota instanceof Nota && $nota->chave === $chave && ($melhor === null || count($nota->itens) > count($melhor->itens))) {
                $melhor = $nota;
            }
        }
        return $melhor;
    }

    /** @return array{0:int,1:int} [novos, cancelados] */
    private function processarDoc(string $base64, string $schema, int $moradorId): array
    {
        $xml = gzdecode((string) base64_decode($base64));
        if ($xml === false) {
            return [0, 0];
        }
        $lido = LeitorXml::ler($xml);
        $tipo = match (true) {
            str_starts_with($schema, 'procNFe') => 'nfe',
            str_starts_with($schema, 'resNFe') => 'resumo',
            default => 'evento',
        };
        $chave = $lido instanceof Nota || $lido instanceof Evento ? $lido->chave : null;
        // Guarda o original de tudo que a SEFAZ entregou (inclusive eventos)
        $doc = Repositorio::guardar($xml, 'sefaz', $tipo, 'application/xml', $schema, $moradorId, $chave);

        if ($lido instanceof Evento) {
            return [0, $lido->tipo === 'cancelamento' ? (Lancamentos::cancelarPorChave($lido->chave, 'evento ' . $lido->codigo) > 0 ? 1 : 0) : 0];
        }
        if ($lido instanceof Nota && $lido->chave) {
            $r = Lancamentos::registrarNota($lido, 'sefaz', $moradorId, $doc['id']);
            return [$r['novo'] ? 1 : 0, 0];
        }
        return [0, 0];
    }

    private function ufDoMorador(int $moradorId): string
    {
        $st = App::db()->prepare('SELECT uf FROM moradores WHERE id = ?');
        $st->execute([$moradorId]);
        return (string) ($st->fetchColumn() ?: 'SP');
    }

    public static function retorno(string $xml): \SimpleXMLElement
    {
        $sx = @simplexml_load_string($xml);
        $ret = $sx === false ? [] : $sx->xpath('//*[local-name()="retDistDFeInt"]');
        if (!$ret) {
            throw new \RuntimeException('Resposta inesperada da SEFAZ');
        }
        $limpo = simplexml_load_string((string) preg_replace('/\sxmlns(:\w+)?="[^"]+"/', '', (string) $ret[0]->asXML()));
        if ($limpo === false) {
            throw new \RuntimeException('Resposta da SEFAZ ilegível');
        }
        return $limpo;
    }
}
