<?php

declare(strict_types=1);

namespace Erp\WhatsApp;

use Erp\Core\App;
use Erp\Core\Util;

/** Textos de confirmação enviados de volta pelo WhatsApp. */
final class Mensagens
{
    public static function confirmacao(array $l, array $r): string
    {
        $valor = Util::moeda((float) $l['valor'] * max(1, (int) $l['parcelas']));
        $onde = $l['estabelecimento'] ?: ($l['descricao'] ?: 'sem nome');
        $data = date('d/m/Y', strtotime($l['data']));
        $cat = $r['categoria'] ?? 'sem categoria';
        $ref = '#' . $l['id'];

        if ($r['duplicado']) {
            return "ℹ️ Esse documento já estava lançado ($ref: $onde, $valor em $data). Não lancei de novo.";
        }
        if ($l['status'] === 'pendente') {
            return "⚠️ Recebi ($ref), mas não consegui ler tudo" . ((float) $l['valor'] > 0 ? '' : ' (valor não identificado)')
                . '. Ficou como "conferir" no painel.';
        }
        $tipo = $l['tipo'] === 'receita' ? 'Receita lançada' : 'Despesa lançada';
        $parc = (int) $l['parcelas'] > 1 ? " em {$l['parcelas']}x de " . Util::moeda((float) $l['valor']) : '';
        return "✅ $tipo $ref\n$onde\n$valor$parc · $data\nCategoria: $cat";
    }
}
