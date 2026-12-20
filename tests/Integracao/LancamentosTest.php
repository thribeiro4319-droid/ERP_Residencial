<?php

declare(strict_types=1);

namespace Erp\Testes\Integracao;

use Erp\Core\App;
use Erp\Documentos\LeitorXml;
use Erp\Documentos\Nota;
use Erp\Documentos\Repositorio;
use Erp\Financeiro\Cartoes;
use Erp\Financeiro\Classificador;
use Erp\Financeiro\Lancamentos;
use Erp\Financeiro\Relatorios;
use Erp\Auth\Autenticacao;
use Erp\Auth\Usuario;
use Erp\Testes\TesteBase;

final class LancamentosTest extends TesteBase
{
    public function testNaoDuplicaPelaChaveNemPeloArquivo(): void
    {
        $m = $this->criarMorador();
        $xml = $this->fixture('nfe-proc.xml');
        $doc = Repositorio::guardar($xml, 'whatsapp', 'nfe', 'application/xml', 'nota.xml', $m);
        $r1 = Lancamentos::registrarNota(LeitorXml::ler($xml), 'whatsapp', $m, $doc['id']);
        $this->assertTrue($r1['novo']);

        // Mesmo arquivo de novo
        $doc2 = Repositorio::guardar($xml, 'whatsapp', 'nfe', 'application/xml', 'nota.xml', $m);
        $this->assertFalse($doc2['novo']);
        $this->assertSame($doc['id'], $doc2['id']);
        $r2 = Lancamentos::registrarNota(LeitorXml::ler($xml), 'whatsapp', $m, $doc2['id']);
        $this->assertTrue($r2['duplicado']);

        // Mesma nota vinda da SEFAZ (resumo) depois
        $resumo = new Nota();
        $resumo->chave = '35261212345678000199550010000001231000012343';
        $resumo->valor = 77.8;
        $resumo->data = '2026-12-18';
        $r3 = Lancamentos::registrarNota($resumo, 'sefaz', $m);
        $this->assertTrue($r3['duplicado']);
        $this->assertSame(1, $this->contar('lancamentos'));
        $this->assertSame(1, $this->contar('documentos'));
        $this->assertSame(2, $this->contar('itens'));
    }

    public function testDuplicidadeSemChave(): void
    {
        $m = $this->criarMorador();
        $n = new Nota();
        $n->estabelecimento = 'Padaria Central';
        $n->valor = 23.5;
        $n->data = '2026-12-19';
        $this->assertTrue(Lancamentos::registrarNota($n, 'whatsapp', $m)['novo']);
        $this->assertTrue(Lancamentos::registrarNota(clone $n, 'whatsapp', $m)['duplicado']);
        $this->assertSame(1, $this->contar('lancamentos'));
    }

    public function testResumoCompletadoPelaFotoDepois(): void
    {
        $m = $this->criarMorador();
        $resumo = LeitorXml::ler($this->fixture('res-nfe.xml'));
        Lancamentos::registrarNota($resumo, 'sefaz', $m);
        $foto = new Nota();
        $foto->chave = $resumo->chave;
        $foto->itens = [['descricao' => 'NOTEBOOK', 'quantidade' => 1.0, 'valor_unitario' => 1999.0, 'valor_total' => 1999.0]];
        $r = Lancamentos::registrarNota($foto, 'whatsapp', $m);
        $this->assertTrue($r['duplicado']);
        $this->assertSame(1, $this->contar('itens', 'lancamento_id = ?', [$r['id']]));
    }

    public function testCancelamentoPorEvento(): void
    {
        $m = $this->criarMorador();
        Lancamentos::registrarNota(LeitorXml::ler($this->fixture('res-nfe.xml')), 'sefaz', $m);
        $ev = LeitorXml::ler($this->fixture('res-evento-cancelamento.xml'));
        $this->assertSame(1, Lancamentos::cancelarPorChave($ev->chave, 'teste'));
        $this->assertSame(1, $this->contar('lancamentos', "status = 'cancelado'"));
        $this->assertSame(0, Lancamentos::cancelarPorChave($ev->chave, 'teste'), 'cancelar de novo não muda nada');
    }

    public function testClassificacaoAprendeComACorrecao(): void
    {
        $m = $this->criarMorador();
        $n = new Nota();
        $n->estabelecimento = 'XYZ COMERCIO LTDA';
        $n->cnpj = '44555666000177';
        $n->valor = 100;
        $n->data = '2026-12-01';
        $r = Lancamentos::registrarNota($n, 'whatsapp', $m);
        $this->assertSame('Outros', $r['categoria']);

        $educ = (int) App::db()->query("SELECT id FROM categorias WHERE nome = 'Educação'")->fetchColumn();
        $uid = Autenticacao::criarUsuario('T', 't@x.com', 'SenhaForte123', 'admin', null);
        Lancamentos::editar($r['id'], ['categoria_id' => $educ], $uid);

        $n2 = clone $n;
        $n2->data = '2026-12-15';
        $r2 = Lancamentos::registrarNota($n2, 'whatsapp', $m);
        $this->assertSame('Educação', $r2['categoria']);
        $this->assertSame('regra_cnpj', Lancamentos::buscar($r2['id'])['classificado_por']);
        $this->assertSame(1, $this->contar('auditoria', "acao = 'lancamento_editado'"));
    }

    public function testClassificaPorPalavraDoEstabelecimento(): void
    {
        $n = new Nota();
        $n->estabelecimento = 'Drogaria São Paulo';
        $this->assertSame('palavra', Classificador::classificar($n)['por']);
    }

    public function testClassificaConcessionariaSemFalsoPositivo(): void
    {
        $n = new Nota();
        $contas = (int) App::db()->query("SELECT id FROM categorias WHERE nome = 'Contas e serviços'")->fetchColumn();
        $n->estabelecimento = 'ENEL DISTRIBUICAO SAO PAULO';
        $this->assertSame($contas, Classificador::classificar($n)['categoria_id']);
        $n->estabelecimento = 'Delight Doces Finos';
        $this->assertNotSame($contas, Classificador::classificar($n)['categoria_id']);
    }

    public function testParcelasNoCartao(): void
    {
        $m = $this->criarMorador();
        App::db()->prepare('INSERT INTO cartoes (morador_id, nome, dia_fechamento, dia_vencimento) VALUES (?, ?, 5, 12)')->execute([$m, 'Nubank']);
        $n = new Nota();
        $n->estabelecimento = 'Loja de Móveis';
        $n->valor = 1000.00;
        $n->data = '2026-12-10';
        $n->formaPagamento = 'credito';
        $n->parcelas = 3;
        $r = Lancamentos::registrarNota($n, 'whatsapp', $m);
        $this->assertCount(3, $r['ids']);
        $linhas = App::db()->query('SELECT valor, fatura_mes, vencimento, pago, parcela FROM lancamentos ORDER BY parcela')->fetchAll();
        $this->assertSame(['333.33', '333.33', '333.34'], array_column($linhas, 'valor'));
        $this->assertSame(['2027-01', '2027-02', '2027-03'], array_column($linhas, 'fatura_mes'));
        $this->assertSame('2027-01-12', $linhas[0]['vencimento']);

        $cartao = (int) App::db()->query('SELECT id FROM cartoes')->fetchColumn();
        $f = Cartoes::fatura($cartao, '2027-01');
        $this->assertSame(333.33, $f['total']);
        Cartoes::pagarFatura($cartao, '2027-01', 333.33, '2027-01-12');
        $this->assertSame(1, $this->contar('lancamentos', 'pago = 1'));
    }

    public function testResumoEComparativo(): void
    {
        $m = $this->criarMorador();
        $u = Usuario::carregar(Autenticacao::criarUsuario('T', 't2@x.com', 'SenhaForte123', 'admin', null));
        Lancamentos::inserirCompra(['morador_id' => $m, 'tipo' => 'receita', 'data' => '2026-12-05', 'valor' => 5000]);
        Lancamentos::inserirCompra(['morador_id' => $m, 'data' => '2026-12-06', 'valor' => 1200.5]);
        Lancamentos::inserirCompra(['morador_id' => $m, 'data' => '2026-11-06', 'valor' => 800]);
        $id = Lancamentos::inserirCompra(['morador_id' => $m, 'data' => '2026-12-07', 'valor' => 999])[0];
        App::db()->exec("UPDATE lancamentos SET status = 'cancelado' WHERE id = $id");

        $r = Relatorios::resumoMes($u, '2026-12');
        $this->assertSame(5000.0, $r['receitas']);
        $this->assertSame(1200.5, $r['despesas'], 'cancelados não entram');
        $this->assertSame(3799.5, $r['saldo']);

        $c = Relatorios::comparativo($u, '2026-12', 3);
        $this->assertSame(['2026-10', '2026-11', '2026-12'], $c['meses']);
        $this->assertSame([0.0, 800.0, 1200.5], $c['despesas']);

        $csv = Relatorios::csv($u, '2026-12-01', '2026-12-31');
        $this->assertStringContainsString('1200,50', $csv);
    }

    public function testRetencaoApagaSoOVencido(): void
    {
        $m = $this->criarMorador();
        $d1 = Repositorio::guardar('conteudo antigo', 'upload', 'texto', 'text/plain', null, $m);
        Repositorio::guardar('conteudo novo', 'upload', 'texto', 'text/plain', null, $m);
        App::db()->exec("UPDATE documentos SET reter_ate = '2020-01-01' WHERE id = {$d1['id']}");
        $this->assertSame(1, Repositorio::aplicarRetencao());
        $this->assertSame(1, $this->contar('documentos'));
    }
}
