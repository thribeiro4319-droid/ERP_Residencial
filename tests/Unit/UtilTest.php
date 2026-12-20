<?php

declare(strict_types=1);

namespace Erp\Testes\Unit;

use Erp\Cadastro\Moradores;
use Erp\Core\Util;
use Erp\Financeiro\Cartoes;
use Erp\Financeiro\Classificador;
use PHPUnit\Framework\TestCase;

final class UtilTest extends TestCase
{
    public function testNumerosNoFormatoBrasileiro(): void
    {
        $this->assertSame(1234.56, Util::numero('R$ 1.234,56'));
        $this->assertSame(12.5, Util::numero('12.5'));
        $this->assertSame(3.0, Util::numero('Qtde.: 3'));
        $this->assertSame(0.5, Util::numero('0,5'));
        $this->assertNull(Util::numero('abc'));
    }

    public function testDatas(): void
    {
        $this->assertSame('2026-12-20', Util::data('20/12/2026 10:00'));
        $this->assertSame('2026-12-18', Util::data('2026-12-18T10:15:00-03:00'));
        $this->assertNull(Util::data('ontem'));
    }

    public function testChaveDeAcessoComDigitoVerificador(): void
    {
        $this->assertTrue(Util::chaveValida('35261212345678000199550010000001231000012343'));
        $this->assertFalse(Util::chaveValida('35261212345678000199550010000001231000012344'));
        $this->assertSame('35261212345678000199650010000012341000123451',
            Util::acharChave('https://www.nfce.fazenda.sp.gov.br/qrcode?p=35261212345678000199650010000012341000123451|2|1|1|abc'));
        $this->assertSame('35261212345678000199650010000012341000123451',
            Util::acharChave('chave 3526 1212 3456 7800 0199 6500 1000 0012 3410 0012 3451'));
        $this->assertNull(Util::acharChave('1234'));
    }

    public function testMoedaBrasileira(): void
    {
        $this->assertSame('R$ 1.234,50', Util::moeda(1234.5));
    }

    public function testCpf(): void
    {
        $this->assertTrue(Moradores::cpfValido('529.982.247-25'));
        $this->assertFalse(Moradores::cpfValido('111.111.111-11'));
        $this->assertFalse(Moradores::cpfValido('529.982.247-26'));
    }

    public function testFaturaDoCartao(): void
    {
        // Fecha dia 5, vence dia 12: compra dia 3 cai na fatura do mesmo mês; dia 5 ou depois, na seguinte
        $this->assertSame('2026-12', Cartoes::mesFatura('2026-12-03', 5, 12));
        $this->assertSame('2027-01', Cartoes::mesFatura('2026-12-05', 5, 12));
        // Fecha dia 25, vence dia 3 do mês seguinte
        $this->assertSame('2027-01', Cartoes::mesFatura('2026-12-10', 25, 3));
        $this->assertSame('2027-02', Cartoes::mesFatura('2026-12-26', 25, 3));
        // Parcela 3 de uma compra
        $this->assertSame('2027-02', Cartoes::mesFatura('2026-12-03', 5, 12, 3));
        $this->assertSame('2027-02-28', Cartoes::dataVencimento('2027-02', 30));
    }

    public function testNormalizacaoParaClassificar(): void
    {
        $this->assertSame('acougue sao joao', Classificador::normalizar('  AÇOUGUE   São João '));
    }
}
