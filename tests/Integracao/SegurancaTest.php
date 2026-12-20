<?php

declare(strict_types=1);

namespace Erp\Testes\Integracao;

use Erp\Auth\Autenticacao;
use Erp\Auth\Totp;
use Erp\Auth\Usuario;
use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Core\Cofre;
use Erp\Financeiro\Lancamentos;
use Erp\Testes\TesteBase;

final class SegurancaTest extends TesteBase
{
    public function testCofreCriptografaEDetectaAlteracao(): void
    {
        Cofre::guardar('waha_api_key', 'segredo-super-secreto');
        $bruto = App::db()->query("SELECT valor_cripto FROM cofre WHERE nome = 'waha_api_key'")->fetchColumn();
        $this->assertStringNotContainsString('segredo-super-secreto', $bruto);
        $this->assertSame('segredo-super-secreto', Cofre::ler('waha_api_key'));

        // Copiar o segredo para outro nome não funciona (contexto amarrado)
        App::db()->prepare("INSERT INTO cofre (nome, valor_cripto) VALUES ('outro', ?)")->execute([$bruto]);
        $this->expectException(\RuntimeException::class);
        Cofre::ler('outro');
    }

    public function testSenhaFracaRecusada(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Autenticacao::criarUsuario('A', 'a@x.com', 'curta', 'admin', null);
    }

    public function testLoginComMfaEBloqueio(): void
    {
        $id = Autenticacao::criarUsuario('Thiago', 'Thiago@Exemplo.com', 'SenhaForte123', 'admin', null);

        $r = Autenticacao::verificarSenha('thiago@exemplo.com', 'SenhaForte123');
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['configurar_mfa'], 'primeiro acesso exige cadastrar o MFA');

        $segredo = Autenticacao::prepararMfa($id);
        $this->assertFalse(Autenticacao::ativarMfa($id, '000000'));
        $this->assertTrue(Autenticacao::ativarMfa($id, Totp::codigo($segredo, intdiv(time(), 30))));
        $this->assertTrue(Autenticacao::verificarSenha('thiago@exemplo.com', 'SenhaForte123')['precisa_mfa']);
        // O segredo do MFA não fica legível no banco
        $this->assertStringNotContainsString($segredo, (string) App::db()->query("SELECT mfa_segredo_cripto FROM usuarios WHERE id = $id")->fetchColumn());

        // 5 senhas erradas bloqueiam, mesmo com a senha certa depois
        for ($i = 0; $i < Autenticacao::MAX_FALHAS; $i++) {
            $this->assertFalse(Autenticacao::verificarSenha('thiago@exemplo.com', 'errada')['ok']);
        }
        $r = Autenticacao::verificarSenha('thiago@exemplo.com', 'SenhaForte123');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('bloqueado', $r['erro']);
        $this->assertGreaterThan(0, $this->contar('auditoria', "acao = 'login_bloqueado'"));
    }

    public function testSemAcessoCruzadoSemAutorizacao(): void
    {
        $ana = $this->criarMorador('Ana', '11144477735', '5511911112222');
        $bia = $this->criarMorador('Bia', '52998224725', '5511933334444');
        $uAna = Usuario::carregar(Autenticacao::criarUsuario('Ana', 'ana@x.com', 'SenhaForte123', 'morador', $ana));

        $this->assertTrue($uAna->podeVer($ana));
        $this->assertFalse($uAna->podeVer($bia), 'Ana não vê os dados da Bia sem autorização');
        $this->assertFalse($uAna->podeEditar($bia));

        Lancamentos::inserirCompra(['morador_id' => $bia, 'data' => '2026-12-01', 'valor' => 50, 'estabelecimento' => 'Privado da Bia']);
        $visiveis = App::db()->query('SELECT COUNT(*) FROM lancamentos l WHERE ' . $uAna->filtroSql('l.morador_id'))->fetchColumn();
        $this->assertSame(0, (int) $visiveis);

        // Bia autoriza Ana a ver
        App::db()->prepare("INSERT INTO permissoes (usuario_id, morador_id, nivel) VALUES (?, ?, 'ver')")->execute([$uAna->id, $bia]);
        $uAna = Usuario::carregar($uAna->id);
        $this->assertTrue($uAna->podeVer($bia));
        $this->assertFalse($uAna->podeEditar($bia), 'autorização só de leitura');
        $this->assertSame(1, (int) App::db()->query('SELECT COUNT(*) FROM lancamentos l WHERE ' . $uAna->filtroSql('l.morador_id'))->fetchColumn());

        // Usuário "leitura" nunca edita
        $leitor = Usuario::carregar(Autenticacao::criarUsuario('Vó', 'vo@x.com', 'SenhaForte123', 'leitura', $ana));
        $this->assertFalse($leitor->podeEditar($ana));
    }

    public function testAuditoriaEncadeadaDetectaAdulteracao(): void
    {
        Auditoria::registrar('teste_1', 'x', 1, ['a' => 1]);
        Auditoria::registrar('teste_2', 'x', 2, ['senha' => 'nao-pode-aparecer']);
        Auditoria::registrar('teste_3', 'x', 3);
        $this->assertTrue(Auditoria::verificar()['ok']);
        $this->assertStringNotContainsString('nao-pode-aparecer', (string) App::db()->query("SELECT dados FROM auditoria WHERE acao='teste_2'")->fetchColumn());

        App::db()->exec("UPDATE auditoria SET acao = 'adulterado' WHERE acao = 'teste_2'");
        $v = Auditoria::verificar();
        $this->assertFalse($v['ok']);
        $this->assertNotNull($v['quebra_em']);
    }
}
