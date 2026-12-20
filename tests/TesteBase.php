<?php

declare(strict_types=1);

namespace Erp\Testes;

use Erp\Core\App;
use PHPUnit\Framework\TestCase;

abstract class TesteBase extends TestCase
{
    private const TABELAS = ['itens', 'lancamentos', 'documentos', 'whatsapp_fila', 'whatsapp_saida', 'permissoes', 'usuarios',
        'certificados', 'nsu_controle', 'regras_classificacao', 'faturas_pagas', 'cartoes', 'moradores', 'auditoria', 'cofre'];

    protected function setUp(): void
    {
        $db = App::db();
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::TABELAS as $t) {
            $db->exec("DELETE FROM `$t`");
        }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
        App::definirOpcao('whatsapp_confirmar', '1');
        App::definirOpcao('fiscal_ambiente', '2');
    }

    protected function criarMorador(string $nome = 'Thiago', ?string $cpf = '52998224725', ?string $whats = '5511987654321'): int
    {
        App::db()->prepare('INSERT INTO moradores (nome, cpf, whatsapp, uf, autoriza_busca_fiscal) VALUES (?, ?, ?, ?, 1)')
            ->execute([$nome, $cpf, $whats, 'SP']);
        return (int) App::db()->lastInsertId();
    }

    protected function contar(string $tabela, string $where = '1=1', array $p = []): int
    {
        $st = App::db()->prepare("SELECT COUNT(*) FROM `$tabela` WHERE $where");
        $st->execute($p);
        return (int) $st->fetchColumn();
    }

    protected function fixture(string $nome): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/' . $nome);
    }
}
