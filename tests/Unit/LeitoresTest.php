<?php

declare(strict_types=1);

namespace Erp\Testes\Unit;

use Erp\Documentos\Evento;
use Erp\Documentos\LeitorXml;
use Erp\Documentos\Nota;
use Erp\Documentos\PortalNfce;
use PHPUnit\Framework\TestCase;

/**
 * Os XMLs em tests/fixtures foram montados à mão seguindo os leiautes oficiais
 * (NF-e 4.00, resNFe/resEvento 1.01 e NFS-e Nacional 1.00). Não são notas reais.
 */
final class LeitoresTest extends TestCase
{
    private function fx(string $n): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/fixtures/' . $n);
    }

    public function testNfeCompleta(): void
    {
        $n = LeitorXml::ler($this->fx('nfe-proc.xml'));
        $this->assertInstanceOf(Nota::class, $n);
        $this->assertSame('35261212345678000199550010000001231000012343', $n->chave);
        $this->assertSame('Drogaria Saúde Total', $n->estabelecimento);
        $this->assertSame('12345678000199', $n->cnpj);
        $this->assertSame('52998224725', $n->destinatarioDoc);
        $this->assertSame('2026-12-18', $n->data);
        $this->assertSame(77.8, $n->valor);
        $this->assertSame('pix', $n->formaPagamento);
        $this->assertCount(2, $n->itens);
        $this->assertSame('55', $n->modelo());
    }

    public function testResumoDaDistribuicao(): void
    {
        $n = LeitorXml::ler($this->fx('res-nfe.xml'));
        $this->assertInstanceOf(Nota::class, $n);
        $this->assertSame(1999.0, $n->valor);
        $this->assertSame('resumo', $n->tipoDocumento);
    }

    public function testEventosDeCancelamento(): void
    {
        $e = LeitorXml::ler($this->fx('res-evento-cancelamento.xml'));
        $this->assertInstanceOf(Evento::class, $e);
        $this->assertSame('cancelamento', $e->tipo);
        $this->assertSame('35261298765432000155550010000009991000099990', $e->chave);

        $e2 = LeitorXml::ler($this->fx('nfse-evento-cancelamento.xml'));
        $this->assertInstanceOf(Evento::class, $e2);
        $this->assertSame('cancelamento', $e2->tipo);
    }

    public function testNfseNacional(): void
    {
        $n = LeitorXml::ler($this->fx('nfse-tomador.xml'));
        $this->assertInstanceOf(Nota::class, $n);
        $this->assertSame('nfse', $n->tipoDocumento);
        $this->assertSame(450.0, $n->valor);
        $this->assertSame('11222333000144', $n->cnpj);
        $this->assertSame('52998224725', $n->destinatarioDoc);
        $this->assertSame('2026-12-10', $n->data);
        $this->assertStringContainsString('inglês', (string) $n->descricao);
        $this->assertSame(50, strlen((string) $n->chave));

        $p = LeitorXml::ler($this->fx('nfse-prestador.xml'));
        $this->assertSame('52998224725', $p->emitenteDoc);
        $this->assertSame('CLIENTE CONSULTORIA LTDA', $p->destinatarioNome);
    }

    public function testXmlInvalido(): void
    {
        $this->assertNull(LeitorXml::ler('não é xml'));
        $this->assertNull(LeitorXml::ler('<outro/>'));
    }

    public function testPaginaDaNfce(): void
    {
        $n = PortalNfce::lerHtml($this->fx('nfce-portal.html'));
        $this->assertSame('SUPERMERCADO BOM PREÇO LTDA', $n->estabelecimento);
        $this->assertSame('12345678000199', $n->cnpj);
        $this->assertSame(44.37, $n->valor);
        $this->assertSame('2026-12-19', $n->data);
        $this->assertSame('35261212345678000199650010000012341000123451', $n->chave);
        $this->assertCount(2, $n->itens);
        $this->assertSame(3.0, $n->itens[0]['quantidade']);
    }

    public function testSoConsultaSitesDaFazenda(): void
    {
        $this->assertTrue(PortalNfce::urlPermitida('https://www.nfce.fazenda.sp.gov.br/qrcode?p=1'));
        $this->assertFalse(PortalNfce::urlPermitida('https://site-malicioso.com/?p=1'));
        $this->assertFalse(PortalNfce::urlPermitida('file:///etc/passwd'));
    }
}
