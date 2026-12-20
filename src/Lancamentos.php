<?php

declare(strict_types=1);

namespace Erp;

/** Gravação e consulta de lançamentos e categorias. */
final class Lancamentos
{
    /** @return list<array{id:int,nome:string,palavras_chave:?string}> */
    public static function categorias(): array
    {
        return App::db()->query('SELECT id, nome, palavras_chave FROM categorias ORDER BY nome')->fetchAll();
    }

    public static function categoriaId(?string $nomeSugerido, ?string $estabelecimento): ?int
    {
        $cats = self::categorias();
        if ($nomeSugerido) {
            foreach ($cats as $c) {
                if (mb_strtolower($c['nome']) === mb_strtolower(trim($nomeSugerido))) {
                    return (int) $c['id'];
                }
            }
        }
        $alvo = mb_strtolower((string) $estabelecimento);
        if ($alvo !== '') {
            foreach ($cats as $c) {
                foreach (array_filter(array_map('trim', explode(',', (string) $c['palavras_chave']))) as $p) {
                    if (str_contains($alvo, mb_strtolower($p))) {
                        return (int) $c['id'];
                    }
                }
            }
        }
        foreach ($cats as $c) {
            if ($c['nome'] === 'Outros') {
                return (int) $c['id'];
            }
        }
        return null;
    }

    public static function porChave(string $chave): ?array
    {
        $st = App::db()->prepare('SELECT * FROM lancamentos WHERE chave_acesso = ?');
        $st->execute([$chave]);
        return $st->fetch() ?: null;
    }

    /**
     * Cria um lançamento a partir de uma nota, ou completa o que já existe com a mesma chave.
     * @return array{id:int,novo:bool}
     */
    public static function salvarNota(Nota $nota, string $origem, ?string $enviadoPor = null, ?string $arquivo = null): array
    {
        $db = App::db();
        $existente = $nota->chave ? self::porChave($nota->chave) : null;

        if ($existente) {
            // Completa dados faltantes (ex.: SEFAZ trouxe o resumo e depois chegou a foto com os itens)
            $db->prepare('UPDATE lancamentos SET
                    estabelecimento = COALESCE(estabelecimento, ?), cnpj_emitente = COALESCE(cnpj_emitente, ?),
                    valor = IF(valor = 0, ?, valor), arquivo = COALESCE(arquivo, ?),
                    status = IF(valor > 0, "confirmado", status)
                WHERE id = ?')
                ->execute([$nota->estabelecimento, $nota->cnpj, $nota->valor ?? 0, $arquivo, $existente['id']]);
            self::salvarItensSeVazio((int) $existente['id'], $nota->itens);
            return ['id' => (int) $existente['id'], 'novo' => false];
        }

        $db->prepare('INSERT INTO lancamentos
                (data, estabelecimento, cnpj_emitente, descricao, valor, categoria_id, origem, modelo, chave_acesso, status, enviado_por, arquivo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $nota->data ?? date('Y-m-d'),
                $nota->estabelecimento,
                $nota->cnpj,
                $nota->descricao,
                $nota->valor ?? 0,
                self::categoriaId($nota->categoria, $nota->estabelecimento),
                $origem,
                $nota->modelo(),
                $nota->chave,
                $nota->completa() ? 'confirmado' : 'pendente',
                $enviadoPor,
                $arquivo,
            ]);
        $id = (int) $db->lastInsertId();
        self::salvarItensSeVazio($id, $nota->itens);
        return ['id' => $id, 'novo' => true];
    }

    private static function salvarItensSeVazio(int $lancamentoId, array $itens): void
    {
        if (!$itens) {
            return;
        }
        $db = App::db();
        $st = $db->prepare('SELECT COUNT(*) FROM itens WHERE lancamento_id = ?');
        $st->execute([$lancamentoId]);
        if ((int) $st->fetchColumn() > 0) {
            return;
        }
        $ins = $db->prepare('INSERT INTO itens (lancamento_id, descricao, quantidade, valor_unitario, valor_total) VALUES (?, ?, ?, ?, ?)');
        foreach ($itens as $i) {
            $ins->execute([$lancamentoId, mb_substr($i['descricao'], 0, 255), $i['quantidade'], $i['valor_unitario'], $i['valor_total']]);
        }
    }
}
