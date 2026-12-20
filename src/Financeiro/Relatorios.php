<?php

declare(strict_types=1);

namespace Erp\Financeiro;

use Erp\Auth\Usuario;
use Erp\Core\App;

/** Consultas de relatório, sempre respeitando o que o usuário pode ver. */
final class Relatorios
{
    /** @return array{receitas:float,despesas:float,saldo:float,pendentes:int,a_pagar:float,por_categoria:array<string,float>} */
    public static function resumoMes(Usuario $u, string $mes, ?int $moradorId = null): array
    {
        [$ini, $fim] = self::intervalo($mes);
        $filtro = $u->filtroSql('l.morador_id') . ($moradorId ? ' AND l.morador_id = ' . (int) $moradorId : '');
        $db = App::db();

        $st = $db->prepare("SELECT l.tipo, COALESCE(c.nome, 'Sem categoria') AS categoria, SUM(l.valor) AS total
                            FROM lancamentos l LEFT JOIN categorias c ON c.id = l.categoria_id
                            WHERE l.status <> 'cancelado' AND l.data BETWEEN ? AND ? AND $filtro
                            GROUP BY l.tipo, categoria ORDER BY total DESC");
        $st->execute([$ini, $fim]);
        $r = ['receitas' => 0.0, 'despesas' => 0.0, 'saldo' => 0.0, 'pendentes' => 0, 'a_pagar' => 0.0, 'por_categoria' => []];
        foreach ($st->fetchAll() as $l) {
            $v = (float) $l['total'];
            if ($l['tipo'] === 'receita') {
                $r['receitas'] += $v;
            } else {
                $r['despesas'] += $v;
                $r['por_categoria'][$l['categoria']] = $v;
            }
        }
        $r['saldo'] = round($r['receitas'] - $r['despesas'], 2);

        $st = $db->query("SELECT COUNT(*) FROM lancamentos l WHERE l.status = 'pendente' AND $filtro");
        $r['pendentes'] = (int) $st->fetchColumn();
        $st = $db->prepare("SELECT COALESCE(SUM(l.valor),0) FROM lancamentos l WHERE l.status <> 'cancelado' AND l.tipo = 'despesa'
                            AND l.pago = 0 AND l.vencimento BETWEEN ? AND ? AND $filtro");
        $st->execute([$ini, $fim]);
        $r['a_pagar'] = (float) $st->fetchColumn();
        return $r;
    }

    /**
     * Comparativo dos últimos N meses: receitas, despesas e saldo, e despesa por categoria.
     * @return array{meses:list<string>,receitas:list<float>,despesas:list<float>,saldo:list<float>,categorias:array<string,list<float>>}
     */
    public static function comparativo(Usuario $u, string $mesFinal, int $n = 6, ?int $moradorId = null): array
    {
        $meses = [];
        for ($i = $n - 1; $i >= 0; $i--) {
            $meses[] = (new \DateTimeImmutable("$mesFinal-01"))->modify("-$i months")->format('Y-m');
        }
        [$ini] = self::intervalo($meses[0]);
        [, $fim] = self::intervalo($mesFinal);
        $filtro = $u->filtroSql('l.morador_id') . ($moradorId ? ' AND l.morador_id = ' . (int) $moradorId : '');
        $st = App::db()->prepare("SELECT DATE_FORMAT(l.data, '%Y-%m') AS mes, l.tipo, COALESCE(c.nome, 'Sem categoria') AS categoria, SUM(l.valor) AS total
                                  FROM lancamentos l LEFT JOIN categorias c ON c.id = l.categoria_id
                                  WHERE l.status <> 'cancelado' AND l.data BETWEEN ? AND ? AND $filtro
                                  GROUP BY mes, l.tipo, categoria");
        $st->execute([$ini, $fim]);
        $idx = array_flip($meses);
        $out = ['meses' => $meses, 'receitas' => array_fill(0, $n, 0.0), 'despesas' => array_fill(0, $n, 0.0), 'saldo' => [], 'categorias' => []];
        foreach ($st->fetchAll() as $l) {
            $i = $idx[$l['mes']];
            $v = (float) $l['total'];
            if ($l['tipo'] === 'receita') {
                $out['receitas'][$i] += $v;
            } else {
                $out['despesas'][$i] += $v;
                $out['categorias'][$l['categoria']] ??= array_fill(0, $n, 0.0);
                $out['categorias'][$l['categoria']][$i] += $v;
            }
        }
        foreach ($meses as $i => $_) {
            $out['saldo'][$i] = round($out['receitas'][$i] - $out['despesas'][$i], 2);
        }
        uasort($out['categorias'], fn ($a, $b) => array_sum($b) <=> array_sum($a));
        return $out;
    }

    /** Lançamentos do período em CSV (separador ";" e vírgula decimal, como o Excel brasileiro espera). */
    public static function csv(Usuario $u, string $ini, string $fim): string
    {
        $st = App::db()->prepare('SELECT l.data, l.tipo, m.nome AS morador, l.estabelecimento, l.descricao, c.nome AS categoria, l.valor,
                                         l.forma_pagamento, l.parcela, l.parcelas, l.status, l.origem, l.chave_acesso
                                  FROM lancamentos l LEFT JOIN categorias c ON c.id = l.categoria_id LEFT JOIN moradores m ON m.id = l.morador_id
                                  WHERE l.data BETWEEN ? AND ? AND ' . $u->filtroSql('l.morador_id') . ' ORDER BY l.data, l.id');
        $st->execute([$ini, $fim]);
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, ['Data', 'Tipo', 'Morador', 'Estabelecimento', 'Descrição', 'Categoria', 'Valor', 'Pagamento', 'Parcela', 'Status', 'Origem', 'Chave'], ';', '"', '');
        foreach ($st->fetchAll() as $l) {
            fputcsv($f, [
                date('d/m/Y', strtotime($l['data'])), $l['tipo'], $l['morador'], $l['estabelecimento'], $l['descricao'], $l['categoria'],
                number_format((float) $l['valor'], 2, ',', ''), $l['forma_pagamento'], $l['parcela'] . '/' . $l['parcelas'], $l['status'], $l['origem'],
                $l['chave_acesso'] ? "'" . $l['chave_acesso'] : '',
            ], ';', '"', '');
        }
        rewind($f);
        return (string) stream_get_contents($f);
    }

    /** @return array{0:string,1:string} */
    public static function intervalo(string $mes): array
    {
        $ini = "$mes-01";
        return [$ini, date('Y-m-t', strtotime($ini))];
    }
}
