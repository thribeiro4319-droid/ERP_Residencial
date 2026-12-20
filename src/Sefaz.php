<?php

declare(strict_types=1);

namespace Erp;

use NFePHP\Common\Certificate;
use NFePHP\NFe\Tools;

/**
 * Busca na SEFAZ (Ambiente Nacional, serviço NFeDistribuicaoDFe) as NF-e
 * emitidas contra o CPF do certificado A1.
 * Observação: cupons de consumidor (NFC-e, modelo 65) não são distribuídos por esse serviço.
 */
final class Sefaz
{
    private const MAX_LOTES_POR_EXECUCAO = 20;

    public static function configurada(): bool
    {
        $c = App::config('sefaz');
        return !empty($c['ativo']) && is_file((string) ($c['certificado_arquivo'] ?? '')) && !empty($c['documento']);
    }

    public static function certificado(): Certificate
    {
        $c = App::config('sefaz');
        $pfx = @file_get_contents((string) $c['certificado_arquivo']);
        if ($pfx === false) {
            throw new \RuntimeException('Arquivo do certificado não encontrado');
        }
        return Certificate::readPfx($pfx, (string) $c['certificado_senha']);
    }

    /** @return array{titular:string,validade:\DateTimeInterface,dias:int}|null */
    public static function statusCertificado(): ?array
    {
        if (!self::configurada()) {
            return null;
        }
        try {
            $cert = self::certificado();
            $validade = $cert->getValidTo();
            $dias = (int) floor(($validade->getTimestamp() - time()) / 86400);
            return ['titular' => (string) $cert->getCompanyName(), 'validade' => $validade, 'dias' => $dias];
        } catch (\Throwable $e) {
            App::log('sefaz', 'Certificado inválido: ' . $e->getMessage());
            return null;
        }
    }

    private static function tools(): SefazTools
    {
        $c = App::config('sefaz');
        $config = json_encode([
            'atualizacao' => date('Y-m-d H:i:s'),
            'tpAmb' => (int) ($c['ambiente'] ?? 1),
            'razaosocial' => (string) ($c['nome'] ?: 'Titular'),
            'cnpj' => Util::soDigitos($c['documento']),   // a biblioteca aceita CPF (11 dígitos) neste campo
            'siglaUF' => strtoupper((string) $c['uf']),
            'schemes' => 'PL_009_V4',
            'versao' => '4.00',
        ]);
        $tools = new SefazTools($config, self::certificado(), Util::soDigitos($c['documento']));
        $tools->model(55);
        return $tools;
    }

    /** Roda pelo cron: baixa todos os documentos novos desde o último NSU. */
    public static function sincronizar(): string
    {
        if (!self::configurada()) {
            return 'SEFAZ não configurada';
        }
        $db = App::db();
        $ctl = $db->query('SELECT * FROM sefaz_controle WHERE id = 1')->fetch();
        if ($ctl['bloqueado_ate'] && strtotime($ctl['bloqueado_ate']) > time()) {
            return 'Aguardando liberação da SEFAZ até ' . $ctl['bloqueado_ate'];
        }

        $tools = self::tools();
        $ultNSU = (int) $ctl['ult_nsu'];
        $maxNSU = (int) $ctl['max_nsu'];
        $novos = 0;
        $status = '';
        $bloqueio = null;

        for ($lote = 0; $lote < self::MAX_LOTES_POR_EXECUCAO; $lote++) {
            $xml = $tools->sefazDistDFe($ultNSU);
            $resp = self::resposta($xml);
            $cStat = (string) $resp->cStat;
            $status = "$cStat - " . $resp->xMotivo;

            if ($cStat === '656') {
                // Consumo indevido: a SEFAZ pede para esperar 1 hora
                $bloqueio = date('Y-m-d H:i:s', time() + 3700);
                break;
            }
            if ($cStat !== '138' && $cStat !== '137') {
                break;
            }
            $ultNSU = (int) $resp->ultNSU;
            $maxNSU = (int) $resp->maxNSU;

            foreach ($resp->loteDistDFeInt->docZip ?? [] as $doc) {
                $conteudo = gzdecode(base64_decode((string) $doc));
                $schema = (string) $doc['schema'];
                if ($conteudo === false || !(str_starts_with($schema, 'resNFe') || str_starts_with($schema, 'procNFe'))) {
                    continue; // eventos e outros documentos não viram lançamento
                }
                $nota = LeitorXml::ler($conteudo);
                if ($nota && $nota->chave) {
                    $novo = Lancamentos::salvarNota($nota, 'sefaz')['novo'];
                    $novos += $novo ? 1 : 0;
                    if (str_starts_with($schema, 'resNFe') && !empty(App::config('sefaz')['manifestar_ciencia'])) {
                        self::darCiencia($tools, $nota->chave);
                    }
                }
            }

            // 137 = nada novo; ou já chegou ao fim da fila. A SEFAZ pede 1h de intervalo nesse caso.
            if ($cStat === '137' || $ultNSU >= $maxNSU) {
                $bloqueio = date('Y-m-d H:i:s', time() + 3700);
                break;
            }
        }

        $db->prepare('UPDATE sefaz_controle SET ult_nsu = ?, max_nsu = ?, bloqueado_ate = ?, ultima_execucao = NOW(), ultimo_status = ? WHERE id = 1')
            ->execute([$ultNSU, $maxNSU, $bloqueio, mb_substr("$status | $novos nova(s)", 0, 255)]);
        return "$status | $novos nota(s) nova(s)";
    }

    /** Consulta uma NF-e específica pela chave (o CPF precisa ser o destinatário). */
    public static function consultarChave(string $chave): ?Nota
    {
        $resp = self::resposta(self::tools()->sefazDistDFe(0, 0, $chave));
        if ((string) $resp->cStat !== '138') {
            return null;
        }
        $melhor = null;
        foreach ($resp->loteDistDFeInt->docZip ?? [] as $doc) {
            $nota = LeitorXml::ler((string) gzdecode(base64_decode((string) $doc)));
            if ($nota && $nota->chave === $chave && ($melhor === null || count($nota->itens) > count($melhor->itens))) {
                $melhor = $nota;
            }
        }
        return $melhor;
    }

    private static function darCiencia(Tools $tools, string $chave): void
    {
        try {
            $tools->sefazManifesta($chave, 210210); // Ciência da Operação
        } catch (\Throwable $e) {
            App::log('sefaz', "Ciência da chave $chave: " . $e->getMessage());
        }
    }

    private static function resposta(string $xml): \SimpleXMLElement
    {
        $sx = simplexml_load_string($xml);
        $ret = $sx === false ? [] : $sx->xpath('//*[local-name()="retDistDFeInt"]');
        if (!$ret) {
            throw new \RuntimeException('Resposta inesperada da SEFAZ');
        }
        // Remove namespaces para facilitar o acesso
        return simplexml_load_string(preg_replace('/\sxmlns="[^"]+"/', '', $ret[0]->asXML()));
    }
}
