<?php

declare(strict_types=1);

namespace Erp\Financeiro;

use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Documentos\Nota;

/** Criação, deduplicação, parcelamento, edição e cancelamento de lançamentos. */
final class Lancamentos
{
    /**
     * Registra a nota como lançamento(s). Nunca duplica:
     *  - mesma chave de acesso -> completa o lançamento existente;
     *  - mesmo documento (SHA-256) já lançado -> devolve o existente;
     *  - sem chave: mesmo morador, data, valor e emitente -> considera duplicado.
     *
     * @return array{id:int,novo:bool,duplicado:bool,ids:list<int>,categoria:?string}
     */
    public static function registrarNota(Nota $nota, string $origem, ?int $moradorId, ?int $documentoId = null, ?string $enviadoPor = null): array
    {
        $db = App::db();

        // 1) Mesma chave de acesso
        if ($nota->chave) {
            $st = $db->prepare('SELECT * FROM lancamentos WHERE chave_acesso = ? ORDER BY parcela LIMIT 1');
            $st->execute([$nota->chave]);
            if ($ex = $st->fetch()) {
                self::completar((int) $ex['id'], $nota, $documentoId);
                return self::resultado((int) $ex['id'], false, true);
            }
        }
        // 2) Mesmo arquivo já lançado
        if ($documentoId) {
            $st = $db->prepare('SELECT id FROM lancamentos WHERE documento_id = ? ORDER BY parcela LIMIT 1');
            $st->execute([$documentoId]);
            if ($id = $st->fetchColumn()) {
                return self::resultado((int) $id, false, true);
            }
        }
        // 3) Mesma compra sem chave (ex.: foto e comprovante do mesmo pagamento)
        if (!$nota->chave && $nota->valor && $nota->data) {
            $st = $db->prepare("SELECT id FROM lancamentos WHERE status <> 'cancelado' AND tipo = ? AND data = ? AND valor = ?
                                AND (morador_id <=> ?) AND parcela = 1
                                AND ((cnpj_emitente IS NOT NULL AND cnpj_emitente = ?) OR (estabelecimento IS NOT NULL AND estabelecimento = ?))
                                LIMIT 1");
            $st->execute([$nota->tipoLancamento, $nota->data, round($nota->valor, 2), $moradorId, $nota->cnpj, $nota->estabelecimento]);
            if ($id = $st->fetchColumn()) {
                return self::resultado((int) $id, false, true);
            }
        }

        $class = Classificador::classificar($nota);
        $parcelas = max(1, $nota->parcelas);
        $cartao = $nota->formaPagamento === 'credito' ? Cartoes::padraoDoMorador($moradorId) : null;

        $ids = self::inserirCompra([
            'morador_id' => $moradorId,
            'tipo' => $nota->tipoLancamento,
            'data' => $nota->data ?? date('Y-m-d'),
            'estabelecimento' => $nota->estabelecimento,
            'cnpj_emitente' => $nota->cnpj,
            'descricao' => $nota->descricao,
            'valor' => $nota->valor ?? 0,
            'categoria_id' => $class['categoria_id'],
            'classificado_por' => $class['por'],
            'origem' => $origem,
            'modelo' => $nota->modelo(),
            'chave_acesso' => $nota->chave,
            'status' => $nota->completa() ? 'confirmado' : 'pendente',
            'enviado_por' => $enviadoPor,
            'documento_id' => $documentoId,
            'forma_pagamento' => $nota->formaPagamento,
            'cartao_id' => $cartao['id'] ?? null,
        ], $parcelas, $cartao);

        self::salvarItens($ids[0], $nota->itens);
        Auditoria::registrar('lancamento_criado', 'lancamentos', $ids[0], [
            'origem' => $origem, 'valor' => $nota->valor, 'chave' => $nota->chave, 'parcelas' => $parcelas, 'classificado_por' => $class['por'],
        ]);
        return self::resultado($ids[0], true, false, $ids);
    }

    /**
     * Insere a compra, dividindo em parcelas quando houver.
     * @return list<int>
     */
    public static function inserirCompra(array $d, int $parcelas = 1, ?array $cartao = null): array
    {
        $db = App::db();
        $parcelas = max(1, min(48, $parcelas));
        $total = round((float) $d['valor'], 2);
        $base = floor($total / $parcelas * 100) / 100;
        $compraId = $parcelas > 1 ? bin2hex(random_bytes(8)) : null;
        $ids = [];

        $db->beginTransaction();
        try {
            for ($p = 1; $p <= $parcelas; $p++) {
                $valor = $p === $parcelas ? round($total - $base * ($parcelas - 1), 2) : $base;
                $data = (new \DateTimeImmutable($d['data']))->modify('+' . ($p - 1) . ' months')->format('Y-m-d');
                $faturaMes = $vencimento = null;
                $pago = 1;
                if ($cartao) {
                    $faturaMes = Cartoes::mesFatura($d['data'], (int) $cartao['dia_fechamento'], (int) $cartao['dia_vencimento'], $p);
                    $vencimento = Cartoes::dataVencimento($faturaMes, (int) $cartao['dia_vencimento']);
                    $pago = 0;
                } elseif ($parcelas > 1) {
                    $vencimento = $data;
                    $pago = $p === 1 ? 1 : 0;
                }
                $db->prepare('INSERT INTO lancamentos
                    (morador_id, tipo, data, estabelecimento, cnpj_emitente, descricao, valor, categoria_id, classificado_por, origem, modelo,
                     chave_acesso, status, enviado_por, documento_id, forma_pagamento, cartao_id, compra_id, parcela, parcelas, fatura_mes,
                     vencimento, pago, pago_em, observacao)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([
                        $d['morador_id'] ?? null, $d['tipo'] ?? 'despesa', $data, $d['estabelecimento'] ?? null, $d['cnpj_emitente'] ?? null,
                        $d['descricao'] ?? null, $valor, $d['categoria_id'] ?? null, $d['classificado_por'] ?? null, $d['origem'] ?? 'manual',
                        $d['modelo'] ?? null, $d['chave_acesso'] ?? null, $d['status'] ?? 'confirmado', $d['enviado_por'] ?? null,
                        $p === 1 ? ($d['documento_id'] ?? null) : null, $d['forma_pagamento'] ?? null, $cartao['id'] ?? ($d['cartao_id'] ?? null),
                        $compraId, $p, $parcelas, $faturaMes, $vencimento, $pago, $pago ? $data : null, $d['observacao'] ?? null,
                    ]);
                $ids[] = (int) $db->lastInsertId();
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $ids;
    }

    /** Completa dados que faltavam (ex.: SEFAZ trouxe o resumo e depois chegou a foto com os itens). */
    private static function completar(int $id, Nota $nota, ?int $documentoId): void
    {
        $db = App::db();
        $antes = self::buscar($id);
        $db->prepare("UPDATE lancamentos SET
                estabelecimento = COALESCE(estabelecimento, ?), cnpj_emitente = COALESCE(cnpj_emitente, ?),
                valor = IF(valor = 0 AND parcelas = 1, ?, valor), documento_id = COALESCE(documento_id, ?),
                forma_pagamento = COALESCE(forma_pagamento, ?),
                status = IF(status = 'pendente' AND valor > 0, 'confirmado', status)
            WHERE id = ?")
            ->execute([$nota->estabelecimento, $nota->cnpj, $nota->valor ?? 0, $documentoId, $nota->formaPagamento, $id]);
        self::salvarItens($id, $nota->itens);
        if ($antes && ((float) $antes['valor'] === 0.0 || $antes['estabelecimento'] === null)) {
            Auditoria::registrar('lancamento_completado', 'lancamentos', $id, ['fonte' => $nota->fonte]);
        }
    }

    /** Cancela todos os lançamentos (parcelas) de uma nota cancelada na SEFAZ/ADN. */
    public static function cancelarPorChave(string $chave, string $motivo): int
    {
        $db = App::db();
        $st = $db->prepare("UPDATE lancamentos SET status = 'cancelado', cancelado_em = NOW(),
                            observacao = CONCAT(COALESCE(observacao, ''), ?) WHERE chave_acesso = ? AND status <> 'cancelado'");
        $st->execute([" [Cancelada: $motivo]", $chave]);
        $n = $st->rowCount();
        if ($n > 0) {
            Auditoria::registrar('lancamento_cancelado', 'lancamentos', null, ['chave' => $chave, 'motivo' => $motivo, 'linhas' => $n]);
        }
        return $n;
    }

    public static function buscar(int $id): ?array
    {
        $st = App::db()->prepare('SELECT * FROM lancamentos WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /**
     * Edição pelo usuário. Registra o antes/depois na auditoria e aprende a categoria.
     * @param array{data:string,estabelecimento:?string,descricao:?string,valor:float,categoria_id:?int,tipo:string,forma_pagamento:?string,cartao_id:?int,morador_id:?int,pago:bool} $novo
     */
    public static function editar(int $id, array $novo, int $usuarioId): void
    {
        $antes = self::buscar($id);
        if (!$antes) {
            throw new \RuntimeException('Lançamento não encontrado');
        }
        $campos = ['data', 'estabelecimento', 'descricao', 'valor', 'categoria_id', 'tipo', 'forma_pagamento', 'cartao_id', 'morador_id', 'pago'];
        $sets = [];
        $vals = [];
        $diff = [];
        foreach ($campos as $c) {
            if (!array_key_exists($c, $novo)) {
                continue;
            }
            $v = is_bool($novo[$c]) ? (int) $novo[$c] : $novo[$c];
            if ((string) $antes[$c] !== (string) $v) {
                $diff[$c] = ['de' => $antes[$c], 'para' => $v];
            }
            $sets[] = "$c = ?";
            $vals[] = $v;
        }
        if (isset($novo['categoria_id']) && (string) $antes['categoria_id'] !== (string) $novo['categoria_id']) {
            $sets[] = "classificado_por = 'usuario'";
            Classificador::aprender($antes['cnpj_emitente'], (int) $novo['categoria_id']);
        }
        if (!empty($novo['pago']) && !$antes['pago']) {
            $sets[] = 'pago_em = CURDATE()';
        }
        $sets[] = "status = IF(status = 'pendente', 'confirmado', status)";
        $vals[] = $id;
        App::db()->prepare('UPDATE lancamentos SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
        Auditoria::registrar('lancamento_editado', 'lancamentos', $id, $diff, $usuarioId);
    }

    public static function cancelarManual(int $id, int $usuarioId): void
    {
        $l = self::buscar($id);
        if (!$l) {
            return;
        }
        // Cancela a compra inteira quando parcelada
        if ($l['compra_id']) {
            App::db()->prepare("UPDATE lancamentos SET status = 'cancelado', cancelado_em = NOW() WHERE compra_id = ?")->execute([$l['compra_id']]);
        } else {
            App::db()->prepare("UPDATE lancamentos SET status = 'cancelado', cancelado_em = NOW() WHERE id = ?")->execute([$id]);
        }
        Auditoria::registrar('lancamento_cancelado', 'lancamentos', $id, ['motivo' => 'usuario', 'compra_id' => $l['compra_id']], $usuarioId);
    }

    private static function salvarItens(int $lancamentoId, array $itens): void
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
            $ins->execute([$lancamentoId, mb_substr((string) $i['descricao'], 0, 255), $i['quantidade'], $i['valor_unitario'], $i['valor_total']]);
        }
    }

    /** @return array{id:int,novo:bool,duplicado:bool,ids:list<int>,categoria:?string} */
    private static function resultado(int $id, bool $novo, bool $duplicado, array $ids = []): array
    {
        $st = App::db()->prepare('SELECT c.nome FROM lancamentos l LEFT JOIN categorias c ON c.id = l.categoria_id WHERE l.id = ?');
        $st->execute([$id]);
        return ['id' => $id, 'novo' => $novo, 'duplicado' => $duplicado, 'ids' => $ids ?: [$id], 'categoria' => $st->fetchColumn() ?: null];
    }
}
