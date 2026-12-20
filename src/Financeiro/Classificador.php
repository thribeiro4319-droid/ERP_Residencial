<?php

declare(strict_types=1);

namespace Erp\Financeiro;

use Erp\Core\App;
use Erp\Documentos\Nota;

/**
 * Motor de classificação automática. Ordem:
 *  1. regra por CNPJ do emitente (criada à mão ou aprendida com correções);
 *  2. regras por palavra;
 *  3. palavras-chave da categoria no nome do estabelecimento e nos itens;
 *  4. sugestão da IA (quando o documento foi lido por IA);
 *  5. "Outros" / "Outras receitas".
 */
final class Classificador
{
    /** @return array{categoria_id:?int,por:string} */
    public static function classificar(Nota $nota): array
    {
        $db = App::db();
        $tipo = $nota->tipoLancamento;

        if ($nota->cnpj) {
            $st = $db->prepare("SELECT r.id, r.categoria_id FROM regras_classificacao r JOIN categorias c ON c.id = r.categoria_id
                                WHERE r.tipo = 'cnpj' AND r.valor = ? AND c.tipo = ?");
            $st->execute([$nota->cnpj, $tipo]);
            if ($r = $st->fetch()) {
                $db->prepare('UPDATE regras_classificacao SET usos = usos + 1 WHERE id = ?')->execute([$r['id']]);
                return ['categoria_id' => (int) $r['categoria_id'], 'por' => 'regra_cnpj'];
            }
        }

        $texto = self::normalizar(implode(' ', array_merge([$nota->estabelecimento, $nota->descricao], array_column($nota->itens, 'descricao'))));
        $nome = self::normalizar((string) $nota->estabelecimento);

        if ($texto !== '') {
            $st = $db->prepare("SELECT r.id, r.valor, r.categoria_id FROM regras_classificacao r JOIN categorias c ON c.id = r.categoria_id
                                WHERE r.tipo = 'palavra' AND c.tipo = ? ORDER BY CHAR_LENGTH(r.valor) DESC");
            $st->execute([$tipo]);
            foreach ($st->fetchAll() as $r) {
                if (str_contains($texto, self::normalizar($r['valor']))) {
                    $db->prepare('UPDATE regras_classificacao SET usos = usos + 1 WHERE id = ?')->execute([$r['id']]);
                    return ['categoria_id' => (int) $r['categoria_id'], 'por' => 'palavra'];
                }
            }

            // Palavras-chave da categoria: primeiro no nome do estabelecimento (mais confiável), depois nos itens
            $st = $db->prepare('SELECT id, palavras_chave FROM categorias WHERE tipo = ? AND palavras_chave IS NOT NULL');
            $st->execute([$tipo]);
            $cats = $st->fetchAll();
            foreach ([$nome, $texto] as $alvo) {
                if ($alvo === '') {
                    continue;
                }
                foreach ($cats as $c) {
                    foreach (array_filter(array_map('trim', explode(',', $c['palavras_chave']))) as $p) {
                        if (str_contains($alvo, self::normalizar($p))) {
                            return ['categoria_id' => (int) $c['id'], 'por' => 'palavra'];
                        }
                    }
                }
            }
        }

        if ($nota->categoria) {
            $st = $db->prepare('SELECT id FROM categorias WHERE nome = ? AND tipo = ?');
            $st->execute([$nota->categoria, $tipo]);
            if ($id = $st->fetchColumn()) {
                return ['categoria_id' => (int) $id, 'por' => 'ia'];
            }
        }

        $st = $db->prepare('SELECT id FROM categorias WHERE nome = ?');
        $st->execute([$tipo === 'receita' ? 'Outras receitas' : 'Outros']);
        $id = $st->fetchColumn();
        return ['categoria_id' => $id ? (int) $id : null, 'por' => 'padrao'];
    }

    /** Aprende com a correção feita pelo usuário: o mesmo CNPJ passa a cair nessa categoria. */
    public static function aprender(?string $cnpj, int $categoriaId): void
    {
        if (!$cnpj || strlen($cnpj) !== 14) {
            return;
        }
        App::db()->prepare("INSERT INTO regras_classificacao (tipo, valor, categoria_id, origem) VALUES ('cnpj', ?, ?, 'aprendida')
                            ON DUPLICATE KEY UPDATE categoria_id = VALUES(categoria_id), origem = IF(origem = 'manual', 'manual', 'aprendida')")
            ->execute([$cnpj, $categoriaId]);
    }

    public static function normalizar(string $s): string
    {
        $s = mb_strtolower($s);
        $s = strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
        return trim(preg_replace('/\s+/', ' ', $s) ?? '');
    }
}
