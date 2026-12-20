<?php

declare(strict_types=1);

namespace Erp\Financeiro;

use Erp\Core\App;
use Erp\Core\Auditoria;

/** Cartões de crédito: em qual fatura cai cada compra/parcela e pagamento de faturas. */
final class Cartoes
{
    /**
     * Mês (AAAA-MM) da fatura em que entra a parcela $parcela de uma compra feita em $dataCompra.
     * Compras no dia do fechamento ou depois vão para a fatura seguinte.
     */
    public static function mesFatura(string $dataCompra, int $diaFechamento, int $diaVencimento, int $parcela = 1): string
    {
        $d = new \DateTimeImmutable($dataCompra);
        $fechamento = $d->modify('first day of this month');
        if ((int) $d->format('j') >= $diaFechamento) {
            $fechamento = $fechamento->modify('+1 month');
        }
        $venc = $diaVencimento > $diaFechamento ? $fechamento : $fechamento->modify('+1 month');
        return $venc->modify('+' . ($parcela - 1) . ' months')->format('Y-m');
    }

    public static function dataVencimento(string $mesFatura, int $diaVencimento): string
    {
        $ultimo = (int) (new \DateTimeImmutable("$mesFatura-01"))->format('t');
        return sprintf('%s-%02d', $mesFatura, min($diaVencimento, $ultimo));
    }

    public static function buscar(int $id): ?array
    {
        $st = App::db()->prepare('SELECT * FROM cartoes WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Cartão padrão do morador: só quando ele tem exatamente um cartão ativo. */
    public static function padraoDoMorador(?int $moradorId): ?array
    {
        if ($moradorId === null) {
            return null;
        }
        $st = App::db()->prepare('SELECT * FROM cartoes WHERE morador_id = ? AND ativo = 1');
        $st->execute([$moradorId]);
        $todos = $st->fetchAll();
        return count($todos) === 1 ? $todos[0] : null;
    }

    /** @return array{total:float,itens:list<array>,paga:?array} */
    public static function fatura(int $cartaoId, string $mes): array
    {
        $st = App::db()->prepare("SELECT l.*, c.nome AS categoria FROM lancamentos l LEFT JOIN categorias c ON c.id = l.categoria_id
                                  WHERE l.cartao_id = ? AND l.fatura_mes = ? AND l.status <> 'cancelado' ORDER BY l.data, l.id");
        $st->execute([$cartaoId, $mes]);
        $itens = $st->fetchAll();
        $p = App::db()->prepare('SELECT * FROM faturas_pagas WHERE cartao_id = ? AND mes = ?');
        $p->execute([$cartaoId, $mes]);
        return ['total' => round(array_sum(array_map(fn ($i) => (float) $i['valor'], $itens)), 2), 'itens' => $itens, 'paga' => $p->fetch() ?: null];
    }

    public static function pagarFatura(int $cartaoId, string $mes, float $valor, string $data, ?int $usuarioId = null): void
    {
        $db = App::db();
        $db->beginTransaction();
        $db->prepare('INSERT INTO faturas_pagas (cartao_id, mes, valor, pago_em) VALUES (?, ?, ?, ?)
                      ON DUPLICATE KEY UPDATE valor = VALUES(valor), pago_em = VALUES(pago_em)')
            ->execute([$cartaoId, $mes, $valor, $data]);
        $db->prepare("UPDATE lancamentos SET pago = 1, pago_em = ? WHERE cartao_id = ? AND fatura_mes = ? AND status <> 'cancelado'")
            ->execute([$data, $cartaoId, $mes]);
        $db->commit();
        Auditoria::registrar('fatura_paga', 'cartoes', $cartaoId, ['mes' => $mes, 'valor' => $valor], $usuarioId);
    }
}
