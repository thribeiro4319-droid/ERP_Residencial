<?php

declare(strict_types=1);

namespace Erp\Testes\Integracao;

use Erp\Core\App;
use Erp\Fiscal\Certificados;
use Erp\Fiscal\ClienteAdn;
use Erp\Fiscal\ClienteDistDFe;
use Erp\Fiscal\ControleNsu;
use Erp\Fiscal\DistribuicaoNFe;
use Erp\Fiscal\DistribuicaoNFSe;
use Erp\Testes\TesteBase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use NFePHP\Common\Certificate;

/**
 * Testes do módulo fiscal com DUBLÊS DE TESTE no lugar da SEFAZ e do ADN.
 * Eles verificam a lógica do ERP (NSU, bloqueios, deduplicação, cancelamentos, falhas),
 * não a comunicação real. A validação real é feita em homologação (ver docs/TESTES.md).
 */
final class FiscalTest extends TesteBase
{
    private const SENHA = 'senha-teste';

    private function importarCertificado(int $morador): int
    {
        return Certificados::importar($morador, $this->fixture('certificado-TESTE-autoassinado.pfx'), self::SENHA);
    }

    public function testCertificadoGuardadoCriptografado(): void
    {
        $m = $this->criarMorador();
        $id = $this->importarCertificado($m);
        $linha = App::db()->query("SELECT * FROM certificados WHERE id = $id")->fetch();
        $this->assertStringNotContainsString(self::SENHA, $linha['senha_cripto']);
        $this->assertStringNotContainsString(base64_encode($this->fixture('certificado-TESTE-autoassinado.pfx')), $linha['pfx_cripto']);
        $this->assertSame('52998224725', $linha['documento']);
        $ativo = Certificados::ativoDoMorador($m);
        $this->assertSame('52998224725', $ativo['certificado']->getCpf());
        $this->assertSame(1, $this->contar('auditoria', "acao = 'certificado_importado'"));
    }

    public function testCertificadoRecusadoComSenhaErradaOuCpfDeOutro(): void
    {
        $outro = $this->criarMorador('Outra pessoa', '11144477735', '5511900000000');
        try {
            Certificados::importar($outro, $this->fixture('certificado-TESTE-autoassinado.pfx'), self::SENHA);
            $this->fail('deveria recusar certificado de outro CPF');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('CPF', $e->getMessage());
        }
        $m = $this->criarMorador();
        $this->expectException(\InvalidArgumentException::class);
        Certificados::importar($m, $this->fixture('certificado-TESTE-autoassinado.pfx'), 'senha-errada');
    }

    private function retorno(string $cStat, int $ult, int $max, array $docs = []): string
    {
        $zip = '';
        foreach ($docs as $nsu => [$schema, $xml]) {
            $zip .= sprintf('<docZip NSU="%015d" schema="%s">%s</docZip>', $nsu, $schema, base64_encode(gzencode($xml)));
        }
        return '<soap:Envelope xmlns:soap="http://www.w3.org/2003/05/soap-envelope"><soap:Body><nfeDistDFeInteresseResponse>'
            . '<nfeDistDFeInteresseResult><retDistDFeInt xmlns="http://www.portalfiscal.inf.br/nfe" versao="1.01">'
            . "<tpAmb>2</tpAmb><verAplic>1</verAplic><cStat>$cStat</cStat><xMotivo>Motivo $cStat</xMotivo><dhResp>2026-12-20T10:00:00-03:00</dhResp>"
            . sprintf('<ultNSU>%015d</ultNSU><maxNSU>%015d</maxNSU>', $ult, $max)
            . ($zip ? "<loteDistDFeInt>$zip</loteDistDFeInt>" : '')
            . '</retDistDFeInt></nfeDistDFeInteresseResult></nfeDistDFeInteresseResponse></soap:Body></soap:Envelope>';
    }

    private function clienteRoteirizado(array &$respostas, array &$chamadas): ClienteDistDFe
    {
        return new class ($respostas, $chamadas) implements ClienteDistDFe {
            public function __construct(private array &$respostas, private array &$chamadas)
            {
            }

            public function porNsu(Certificate $cert, string $documento, string $uf, int $ambiente, int $ultNsu): string
            {
                $this->chamadas[] = [$documento, $ambiente, $ultNsu];
                $r = array_shift($this->respostas);
                if ($r instanceof \Throwable) {
                    throw $r;
                }
                return $r;
            }

            public function porChave(Certificate $cert, string $documento, string $uf, int $ambiente, string $chave): string
            {
                return $this->porNsu($cert, $documento, $uf, $ambiente, 0);
            }
        };
    }

    public function testSincronizacaoNfeComNsuCancelamentoEBloqueio(): void
    {
        $m = $this->criarMorador();
        $this->importarCertificado($m);
        $respostas = [
            $this->retorno('138', 3, 5, [
                1 => ['resNFe_v1.01.xsd', $this->fixture('res-nfe.xml')],
                2 => ['procNFe_v4.00.xsd', $this->fixture('nfe-proc.xml')],
                3 => ['resNFe_v1.01.xsd', $this->fixture('res-nfe.xml')], // repetido: não duplica
            ]),
            $this->retorno('138', 5, 5, [
                5 => ['resEvento_v1.01.xsd', $this->fixture('res-evento-cancelamento.xml')],
            ]),
        ];
        $chamadas = [];
        $dist = new DistribuicaoNFe($this->clienteRoteirizado($respostas, $chamadas));

        $r = $dist->sincronizar($m, 2);
        $this->assertSame(2, $r['novos']);
        $this->assertSame(1, $r['cancelados']);
        $this->assertSame([['52998224725', 2, 0], ['52998224725', 2, 3]], $chamadas, 'continua do último NSU');
        $this->assertSame(2, $this->contar('lancamentos'));
        $this->assertSame(1, $this->contar('lancamentos', "status = 'cancelado'"));
        $this->assertSame(3, $this->contar('documentos'), 'originais preservados, sem duplicar');

        $ctl = ControleNsu::obter($m, 'nfe', 2);
        $this->assertSame(5, (int) $ctl['ult_nsu']);
        $this->assertTrue(ControleNsu::bloqueado($ctl), 'chegou ao fim da fila: espera 1 hora');

        // Enquanto bloqueado, não consulta a SEFAZ
        $r2 = $dist->sincronizar($m, 2);
        $this->assertStringStartsWith('Aguardando', $r2['status']);
        $this->assertCount(2, $chamadas);

        // NSU é independente por ambiente
        $this->assertSame(0, (int) ControleNsu::obter($m, 'nfe', 1)['ult_nsu']);
    }

    public function testConsumoIndevidoBloqueiaUmaHora(): void
    {
        $m = $this->criarMorador();
        $this->importarCertificado($m);
        $respostas = [$this->retorno('656', 0, 0)];
        $chamadas = [];
        (new DistribuicaoNFe($this->clienteRoteirizado($respostas, $chamadas)))->sincronizar($m, 2);
        $ctl = ControleNsu::obter($m, 'nfe', 2);
        $this->assertGreaterThan(time() + 3500, strtotime($ctl['bloqueado_ate']));
    }

    public function testFalhaDeConexaoGuardaPosicaoEAgendaRetentativa(): void
    {
        $m = $this->criarMorador();
        $this->importarCertificado($m);
        $respostas = [
            $this->retorno('138', 1, 9, [1 => ['resNFe_v1.01.xsd', $this->fixture('res-nfe.xml')]]),
            new \RuntimeException('timeout'),
        ];
        $chamadas = [];
        try {
            (new DistribuicaoNFe($this->clienteRoteirizado($respostas, $chamadas)))->sincronizar($m, 2);
            $this->fail('deveria repassar o erro');
        } catch (\RuntimeException $e) {
            $this->assertSame('timeout', $e->getMessage());
        }
        $ctl = ControleNsu::obter($m, 'nfe', 2);
        $this->assertSame(1, (int) $ctl['ult_nsu'], 'o que já foi baixado não é perdido');
        $this->assertSame(1, (int) $ctl['falhas_seguidas']);
        $this->assertTrue(ControleNsu::bloqueado($ctl));
        $this->assertSame(1, $this->contar('lancamentos'));

        ControleNsu::falha($m, 'nfe', 2, 'de novo');
        $ctl2 = ControleNsu::obter($m, 'nfe', 2);
        $this->assertGreaterThan(strtotime($ctl['bloqueado_ate']), strtotime($ctl2['bloqueado_ate']), 'espera cresce a cada falha');
    }

    public function testNsuIndependentePorMorador(): void
    {
        $a = $this->criarMorador();
        $this->importarCertificado($a);
        $b = $this->criarMorador('Sem certificado', '11144477735', '5511900000001');
        $respostas = [$this->retorno('137', 0, 0)];
        $chamadas = [];
        $dist = new DistribuicaoNFe($this->clienteRoteirizado($respostas, $chamadas));
        $dist->sincronizar($a, 2);
        $this->assertSame('Sem certificado ativo', $dist->sincronizar($b, 2)['status']);
        $this->assertCount(1, $chamadas);
    }

    private function adn(array $respostas, array &$historico): ClienteAdn
    {
        $stack = HandlerStack::create(new MockHandler($respostas));
        $stack->push(Middleware::history($historico));
        return new ClienteAdn(new Client(['handler' => $stack]));
    }

    private function loteAdn(array $docs): Response
    {
        $lote = [];
        foreach ($docs as $nsu => [$tipo, $xml, $chave]) {
            $lote[] = ['NSU' => $nsu, 'ChaveAcesso' => $chave, 'TipoDocumento' => $tipo, 'TipoEvento' => null,
                'ArquivoXml' => base64_encode(gzencode($xml)), 'DataHoraGeracao' => '2026-12-20T10:00:00'];
        }
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['StatusProcessamento' => 'DOCUMENTOS_LOCALIZADOS', 'LoteDFe' => $lote, 'Erros' => []]));
    }

    public function testNfseNacionalDespesaReceitaECancelamento(): void
    {
        $m = $this->criarMorador();
        $this->importarCertificado($m);
        $hist = [];
        $cliente = $this->adn([
            $this->loteAdn([
                10 => ['NFSE', $this->fixture('nfse-tomador.xml'), '35503082212345678000110000000000000012612000000001'],
                11 => ['NFSE', $this->fixture('nfse-prestador.xml'), '35503082252998224725000000000000000012612000000077'],
            ]),
            $this->loteAdn([12 => ['EVENTO', $this->fixture('nfse-evento-cancelamento.xml'), '35503082212345678000110000000000000012612000000001']]),
            new Response(404, [], json_encode(['StatusProcessamento' => 'NENHUM_DOCUMENTO_LOCALIZADO', 'LoteDFe' => [], 'Erros' => []])),
        ], $hist);

        $r = (new DistribuicaoNFSe($cliente))->sincronizar($m, 2);
        $this->assertSame(2, $r['novos']);
        $this->assertSame(1, $r['cancelados']);
        $this->assertSame('https://adn.producaorestrita.nfse.gov.br/contribuintes/DFe/0', (string) $hist[0]['request']->getUri());
        $this->assertSame('https://adn.producaorestrita.nfse.gov.br/contribuintes/DFe/11', (string) $hist[1]['request']->getUri());
        $this->assertArrayHasKey('cert', $hist[0]['options'], 'autenticação por certificado');

        $receita = App::db()->query("SELECT * FROM lancamentos WHERE tipo = 'receita'")->fetch();
        $this->assertSame('1200.00', $receita['valor']);
        $this->assertSame('CLIENTE CONSULTORIA LTDA', $receita['estabelecimento']);
        $despesa = App::db()->query("SELECT * FROM lancamentos WHERE tipo = 'despesa'")->fetch();
        $this->assertSame('cancelado', $despesa['status']);
        $this->assertSame(12, (int) ControleNsu::obter($m, 'nfse', 2)['ult_nsu']);
        $this->assertSame(0, (int) ControleNsu::obter($m, 'nfe', 2)['ult_nsu'], 'NSU separado por serviço');
        $this->assertSame([], glob(sys_get_temp_dir() . '/adn*') ?: [], 'chave privada temporária apagada');
    }

    public function testNfseErroDoServidorAgendaRetentativa(): void
    {
        $m = $this->criarMorador();
        $this->importarCertificado($m);
        $hist = [];
        $cliente = $this->adn([new Response(503, [], 'Service Unavailable')], $hist);
        $this->expectException(\RuntimeException::class);
        try {
            (new DistribuicaoNFSe($cliente))->sincronizar($m, 2);
        } finally {
            $this->assertSame(1, (int) ControleNsu::obter($m, 'nfse', 2)['falhas_seguidas']);
        }
    }
}
