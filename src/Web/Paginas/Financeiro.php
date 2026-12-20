<?php

declare(strict_types=1);

namespace Erp\Web\Paginas;

use Erp\Cadastro\Moradores;
use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Core\Util;
use Erp\Documentos\Repositorio;
use Erp\Financeiro\Cartoes;
use Erp\Financeiro\Lancamentos;
use Erp\Financeiro\Relatorios;
use Erp\Web\Http;
use Erp\Web\Visao as V;

final class Financeiro
{
    /** Moradores que o usuário pode ver, para filtros. @return array<int,string> */
    private static function moradoresVisiveis(): array
    {
        $u = Http::usuario();
        $out = [];
        foreach (Moradores::listar() as $m) {
            if ($u->podeVer((int) $m['id'])) {
                $out[(int) $m['id']] = $m['nome'];
            }
        }
        return $out;
    }

    private static function moradorFiltro(): ?int
    {
        $m = Http::g('morador');
        if ($m === null || $m === '') {
            return null;
        }
        if (!Http::usuario()->podeVer((int) $m)) {
            Http::negar();
        }
        return (int) $m;
    }

    private static function navMes(string $mes, string $pagina, string $extra = ''): string
    {
        $ant = date('Y-m', strtotime("$mes-01 -1 month"));
        $prox = date('Y-m', strtotime("$mes-01 +1 month"));
        return '<div class="mesnav"><a href="?p=' . $pagina . '&mes=' . $ant . $extra . '" aria-label="Mês anterior">‹</a><h2>' . V::nomeMes($mes)
            . '</h2><a href="?p=' . $pagina . '&mes=' . $prox . $extra . '" aria-label="Próximo mês">›</a></div>';
    }

    private static function filtroMorador(string $pagina, string $mes, ?int $atual): string
    {
        $ms = self::moradoresVisiveis();
        if (count($ms) < 2) {
            return '';
        }
        return '<form class="filtros" method="get"><input type="hidden" name="p" value="' . $pagina . '"><input type="hidden" name="mes" value="' . $mes . '">'
            . V::select('morador', $ms, $atual, 'Toda a família') . '<button class="secundario">Filtrar</button></form>';
    }

    public static function painel(): void
    {
        $u = Http::usuario();
        $mes = Http::mes(Http::g('mes'));
        $mor = self::moradorFiltro();
        $r = Relatorios::resumoMes($u, $mes, $mor);
        $extra = $mor ? "&morador=$mor" : '';

        $alertas = '';
        if ($u->admin()) {
            foreach (App::db()->query("SELECT m.nome, c.valido_ate FROM certificados c JOIN moradores m ON m.id = c.morador_id WHERE c.ativo = 1
                                       AND c.valido_ate < NOW() + INTERVAL 30 DAY")->fetchAll() as $c) {
                $alertas .= '<div class="aviso erro">Certificado de ' . V::e($c['nome']) . ' vence em ' . V::data($c['valido_ate']) . '. Renove em Certificados.</div>';
            }
            $erros = (int) App::db()->query("SELECT COUNT(*) FROM nsu_controle WHERE falhas_seguidas >= 3")->fetchColumn();
            if ($erros) {
                $alertas .= '<div class="aviso erro">A busca de notas fiscais está falhando. Veja em Certificados.</div>';
            }
        }

        $h = $alertas . self::navMes($mes, 'painel', $extra) . self::filtroMorador('painel', $mes, $mor);
        $h .= '<div class="kpis">'
            . '<div class="card kpi"><span>Receitas</span><strong class="pos">' . V::moeda($r['receitas']) . '</strong></div>'
            . '<div class="card kpi"><span>Despesas</span><strong class="ouro">' . V::moeda($r['despesas']) . '</strong></div>'
            . '<div class="card kpi"><span>Saldo</span><strong class="' . ($r['saldo'] < 0 ? 'neg' : 'pos') . '">' . V::moeda($r['saldo']) . '</strong></div>'
            . '<div class="card kpi"><span>A pagar no mês</span><strong>' . V::moeda($r['a_pagar']) . '</strong></div>'
            . '<a href="?p=lancamentos&status=pendente" class="card kpi' . ($r['pendentes'] ? ' alerta' : '') . '"><span>Para conferir</span><strong>' . $r['pendentes'] . '</strong></a>'
            . '</div>';

        if ($r['por_categoria']) {
            $h .= '<div class="card"><h3>Despesas por categoria</h3>';
            foreach ($r['por_categoria'] as $nome => $v) {
                $pct = $r['despesas'] > 0 ? round($v / $r['despesas'] * 100) : 0;
                $h .= '<div class="barra"><span>' . V::e($nome) . '</span><div><i data-pct="' . $pct . '"></i></div><b>' . V::moeda($v) . '</b></div>';
            }
            $h .= '</div>';
        }
        [$ini, $fim] = Relatorios::intervalo($mes);
        $h .= self::tabela($ini, $fim, $mor, null, null, null, 15, 'Últimos lançamentos', "?p=lancamentos&mes=$mes$extra");
        V::pagina('Painel', $h);
    }

    private static function tabela(string $ini, string $fim, ?int $mor, ?string $tipo, ?string $status, ?string $busca, int $limite, string $titulo, ?string $verTudo = null): string
    {
        $u = Http::usuario();
        $where = ['l.data BETWEEN ? AND ?', $u->filtroSql('l.morador_id')];
        $p = [$ini, $fim];
        if ($status === 'pendente') {
            $where = ["l.status = 'pendente'", $u->filtroSql('l.morador_id')];
            $p = [];
        } elseif ($status) {
            $where[] = 'l.status = ?';
            $p[] = $status;
        }
        if ($mor) {
            $where[] = 'l.morador_id = ?';
            $p[] = $mor;
        }
        if ($tipo) {
            $where[] = 'l.tipo = ?';
            $p[] = $tipo;
        }
        if ($busca) {
            $where[] = '(l.estabelecimento LIKE ? OR l.descricao LIKE ?)';
            $p[] = "%$busca%";
            $p[] = "%$busca%";
        }
        $st = App::db()->prepare('SELECT l.*, c.nome AS categoria, m.nome AS morador FROM lancamentos l
            LEFT JOIN categorias c ON c.id = l.categoria_id LEFT JOIN moradores m ON m.id = l.morador_id
            WHERE ' . implode(' AND ', $where) . ' ORDER BY l.data DESC, l.id DESC LIMIT ' . $limite);
        $st->execute($p);
        $linhas = $st->fetchAll();

        $origem = ['manual' => 'Manual', 'whatsapp' => 'WhatsApp', 'sefaz' => 'SEFAZ', 'adn' => 'NFS-e'];
        $h = '<div class="card"><div class="topo"><h3>' . V::e($titulo) . '</h3>' . ($u->papel !== 'leitura' ? '<a class="btn" href="?p=editar">+ Novo</a>' : '') . '</div>'
            . '<div class="rolagem"><table class="lista"><thead><tr><th>Data</th><th>Descrição</th><th>Categoria</th><th class="ocultar-celular">Quem</th><th class="ocultar-celular">Origem</th><th class="num">Valor</th></tr></thead><tbody>';
        foreach ($linhas as $l) {
            $classe = $l['status'] === 'pendente' ? 'pendente' : ($l['status'] === 'cancelado' ? 'cancelado' : '');
            $nome = $l['estabelecimento'] ?: ($l['descricao'] ?: '(sem nome)');
            $tags = ($l['status'] === 'pendente' ? ' <span class="tag erro">conferir</span>' : '')
                . ($l['status'] === 'cancelado' ? ' <span class="tag erro">cancelada</span>' : '')
                . ((int) $l['parcelas'] > 1 ? ' <span class="tag">' . $l['parcela'] . '/' . $l['parcelas'] . '</span>' : '')
                . (!$l['pago'] ? ' <span class="tag aberto">a pagar</span>' : '');
            $h .= '<tr class="' . $classe . '"><td>' . date('d/m', strtotime($l['data'])) . '</td>'
                . '<td><a href="?p=editar&id=' . (int) $l['id'] . '">' . V::e($nome) . '</a>' . $tags . '</td>'
                . '<td>' . V::e($l['categoria']) . '</td><td class="mini ocultar-celular">' . V::e($l['morador'] ?? 'Casa') . '</td>'
                . '<td class="mini ocultar-celular">' . ($origem[$l['origem']] ?? $l['origem']) . '</td>'
                . '<td class="num ' . ($l['tipo'] === 'receita' ? 'pos' : '') . '">' . ($l['tipo'] === 'receita' ? '+ ' : '') . V::moeda($l['valor']) . '</td></tr>';
        }
        if (!$linhas) {
            $h .= '<tr><td colspan="6" class="mini">Nenhum lançamento encontrado.</td></tr>';
        }
        $h .= '</tbody></table></div>' . ($verTudo && count($linhas) >= $limite ? '<p><a href="' . $verTudo . '">Ver todos</a></p>' : '') . '</div>';
        return $h;
    }

    public static function lancamentos(): void
    {
        $mes = Http::mes(Http::g('mes'));
        $mor = self::moradorFiltro();
        [$ini, $fim] = Relatorios::intervalo($mes);
        $tipo = in_array(Http::g('tipo'), ['despesa', 'receita'], true) ? Http::g('tipo') : null;
        $status = in_array(Http::g('status'), ['pendente', 'cancelado', 'confirmado'], true) ? Http::g('status') : null;
        $busca = trim((string) Http::g('q', ''));
        $ms = self::moradoresVisiveis();
        $filtros = '<form class="filtros" method="get"><input type="hidden" name="p" value="lancamentos"><input type="month" name="mes" value="' . $mes . '">'
            . (count($ms) > 1 ? V::select('morador', $ms, $mor, 'Toda a família') : '')
            . V::select('tipo', ['despesa' => 'Despesas', 'receita' => 'Receitas'], $tipo, 'Receitas e despesas')
            . V::select('status', ['confirmado' => 'Confirmados', 'pendente' => 'Para conferir', 'cancelado' => 'Cancelados'], $status, 'Todos')
            . '<input type="search" name="q" placeholder="Buscar" value="' . V::e($busca) . '"><button class="secundario">Filtrar</button>'
            . '<a class="btn secundario" href="?p=csv&mes=' . $mes . '">Exportar CSV</a></form>';
        V::pagina('Lançamentos', $filtros . self::tabela($ini, $fim, $mor, $tipo, $status, $busca ?: null, 500,
            $status === 'pendente' ? 'Para conferir' : 'Lançamentos de ' . V::nomeMes($mes)));
    }

    public static function editar(): void
    {
        $u = Http::usuario();
        $id = (int) Http::g('id', '0');
        $l = $id ? Lancamentos::buscar($id) : null;
        if ($id && (!$l || !$u->podeVer($l['morador_id'] !== null ? (int) $l['morador_id'] : null))) {
            Http::negar();
        }
        $pode = $l ? $u->podeEditar($l['morador_id'] !== null ? (int) $l['morador_id'] : null) : $u->papel !== 'leitura';
        $l ??= ['id' => 0, 'tipo' => 'despesa', 'data' => date('Y-m-d'), 'estabelecimento' => '', 'descricao' => '', 'valor' => '', 'categoria_id' => null,
            'morador_id' => $u->moradorId, 'forma_pagamento' => null, 'cartao_id' => null, 'pago' => 1, 'parcelas' => 1, 'parcela' => 1, 'status' => 'confirmado',
            'documento_id' => null, 'chave_acesso' => null, 'origem' => 'manual', 'classificado_por' => null, 'compra_id' => null, 'vencimento' => null];

        $cats = [];
        foreach (App::db()->query('SELECT id, nome, tipo FROM categorias ORDER BY tipo, nome')->fetchAll() as $c) {
            $cats[$c['id']] = ($c['tipo'] === 'receita' ? 'Receita · ' : '') . $c['nome'];
        }
        $moradores = [];
        foreach (Moradores::listar(true) as $m) {
            if ($u->podeEditar((int) $m['id']) || (int) $m['id'] === (int) $l['morador_id']) {
                $moradores[$m['id']] = $m['nome'];
            }
        }
        $cartoes = [];
        foreach (App::db()->query('SELECT id, nome, final4 FROM cartoes WHERE ativo = 1 ORDER BY nome')->fetchAll() as $c) {
            $cartoes[$c['id']] = $c['nome'] . ($c['final4'] ? ' •••• ' . $c['final4'] : '');
        }
        $formas = ['pix' => 'PIX', 'debito' => 'Débito', 'credito' => 'Crédito', 'dinheiro' => 'Dinheiro', 'boleto' => 'Boleto', 'transferencia' => 'Transferência', 'outro' => 'Outro'];
        $dis = $pode ? '' : ' disabled';

        $h = '<form method="post" action="?p=salvar" class="card form"' . ($pode ? '' : ' inert') . '>' . Http::csrf()
            . '<h2>' . ($l['id'] ? 'Lançamento #' . (int) $l['id'] : 'Novo lançamento') . '</h2>'
            . ($l['status'] === 'cancelado' ? '<div class="aviso erro">Este lançamento está cancelado.</div>' : '')
            . '<input type="hidden" name="id" value="' . (int) $l['id'] . '"><div class="grade2">'
            . '<label>Tipo' . V::select('tipo', ['despesa' => 'Despesa', 'receita' => 'Receita'], $l['tipo']) . '</label>'
            . '<label>De quem' . V::select('morador_id', $moradores, $l['morador_id'], 'Casa (todos)') . '</label>'
            . '<label>Data<input type="date" name="data" value="' . V::e($l['data']) . '" required' . $dis . '></label>'
            . '<label>Valor' . ((int) $l['parcelas'] > 1 ? ' da parcela' : '') . ' (R$)<input name="valor" inputmode="decimal" required value="'
            . V::e($l['valor'] !== '' ? number_format((float) $l['valor'], 2, ',', '.') : '') . '"' . $dis . '></label>'
            . '<label>Estabelecimento / pagador<input name="estabelecimento" maxlength="160" value="' . V::e($l['estabelecimento']) . '"' . $dis . '></label>'
            . '<label>Categoria' . V::select('categoria_id', $cats, $l['categoria_id'], '—') . '</label>'
            . '<label>Forma de pagamento' . V::select('forma_pagamento', $formas, $l['forma_pagamento'], '—') . '</label>'
            . '<label>Cartão' . V::select('cartao_id', $cartoes, $l['cartao_id'], 'Nenhum') . '</label>'
            . (!$l['id'] ? '<label>Parcelas<input type="number" name="parcelas" min="1" max="48" value="1"></label>' : '')
            . '<label class="check"><input type="checkbox" name="pago" value="1"' . ($l['pago'] ? ' checked' : '') . $dis . '> Já foi pago</label>'
            . '</div><label>Descrição<input name="descricao" maxlength="255" value="' . V::e($l['descricao']) . '"' . $dis . '></label>';
        if ($l['id']) {
            $h .= '<p class="mini">Origem: ' . V::e($l['origem']) . ($l['classificado_por'] ? ' · categoria definida por: ' . V::e($l['classificado_por']) : '')
                . ($l['chave_acesso'] ? '<br>Chave: <code>' . V::e($l['chave_acesso']) . '</code>' : '')
                . ($l['vencimento'] ? '<br>Vencimento: ' . V::data($l['vencimento']) : '') . '</p>';
            if ($l['documento_id']) {
                $h .= '<p><a href="?p=documento&id=' . (int) $l['documento_id'] . '" target="_blank" rel="noopener">Ver documento original</a></p>';
            }
        }
        $h .= ($pode ? '<button>Salvar</button>' : '<p class="mini">Você só pode visualizar este lançamento.</p>') . '</form>';

        if ($l['id']) {
            $st = App::db()->prepare('SELECT * FROM itens WHERE lancamento_id = ?');
            $st->execute([$l['id']]);
            if ($itens = $st->fetchAll()) {
                $h .= '<div class="card"><h3>Itens</h3><div class="rolagem"><table><tr><th>Item</th><th class="num">Qtd</th><th class="num">Total</th></tr>';
                foreach ($itens as $i) {
                    $h .= '<tr><td>' . V::e($i['descricao']) . '</td><td class="num">' . rtrim(rtrim(number_format((float) $i['quantidade'], 3, ',', '.'), '0'), ',')
                        . '</td><td class="num">' . V::moeda($i['valor_total']) . '</td></tr>';
                }
                $h .= '</table></div></div>';
            }
            if ($pode && $l['status'] !== 'cancelado') {
                $h .= '<form method="post" action="?p=cancelar" class="direita">' . Http::csrf() . '<input type="hidden" name="id" value="' . (int) $l['id'] . '">'
                    . '<button class="perigo" data-confirmar="Cancelar este lançamento' . ($l['compra_id'] ? ' e todas as parcelas' : '') . '?">Cancelar lançamento</button></form>';
            }
        }
        V::pagina('Lançamento', $h);
    }

    public static function salvar(): void
    {
        Http::exigirPost();
        $u = Http::usuario();
        $id = (int) Http::p('id', '0');
        $morador = Http::p('morador_id') !== '' ? (int) Http::p('morador_id') : null;
        if (!$u->podeEditar($morador)) {
            Http::negar();
        }
        $valor = Util::numero(Http::p('valor'));
        $data = Util::data(Http::p('data'));
        if ($valor === null || $valor < 0 || $data === null) {
            Http::aviso('Informe data e valor válidos.', 'erro');
            Http::ir('?p=editar' . ($id ? "&id=$id" : ''));
        }
        $dados = [
            'data' => $data, 'estabelecimento' => Http::p('estabelecimento') ?: null, 'descricao' => Http::p('descricao') ?: null,
            'valor' => round($valor, 2), 'categoria_id' => Http::p('categoria_id') !== '' ? (int) Http::p('categoria_id') : null,
            'tipo' => Http::p('tipo') === 'receita' ? 'receita' : 'despesa',
            'forma_pagamento' => Http::p('forma_pagamento') ?: null, 'cartao_id' => Http::p('cartao_id') !== '' ? (int) Http::p('cartao_id') : null,
            'morador_id' => $morador, 'pago' => !empty($_POST['pago']),
        ];
        if ($id) {
            $l = Lancamentos::buscar($id);
            if (!$l || !$u->podeEditar($l['morador_id'] !== null ? (int) $l['morador_id'] : null)) {
                Http::negar();
            }
            Lancamentos::editar($id, $dados, $u->id);
        } else {
            $cartao = $dados['cartao_id'] ? Cartoes::buscar($dados['cartao_id']) : null;
            $parcelas = max(1, min(48, (int) Http::p('parcelas', '1')));
            $ids = Lancamentos::inserirCompra($dados + ['origem' => 'manual', 'classificado_por' => 'usuario', 'valor' => $dados['valor']], $parcelas, $cartao);
            if (!$cartao && !$dados['pago']) {
                App::db()->prepare('UPDATE lancamentos SET pago = 0, pago_em = NULL, vencimento = COALESCE(vencimento, data) WHERE id IN (' . implode(',', $ids) . ')')->execute();
            }
            $id = $ids[0];
            Auditoria::registrar('lancamento_criado', 'lancamentos', $id, ['origem' => 'manual', 'valor' => $dados['valor'], 'parcelas' => $parcelas], $u->id);
        }
        Http::aviso('Lançamento salvo.');
        Http::ir('?p=lancamentos&mes=' . substr($data, 0, 7));
    }

    public static function cancelar(): void
    {
        Http::exigirPost();
        $u = Http::usuario();
        $l = Lancamentos::buscar((int) Http::p('id'));
        if (!$l || !$u->podeEditar($l['morador_id'] !== null ? (int) $l['morador_id'] : null)) {
            Http::negar();
        }
        Lancamentos::cancelarManual((int) $l['id'], $u->id);
        Http::aviso('Lançamento cancelado. Ele continua no histórico.');
        Http::ir('?p=editar&id=' . (int) $l['id']);
    }

    public static function documento(): void
    {
        $u = Http::usuario();
        $st = App::db()->prepare('SELECT * FROM documentos WHERE id = ?');
        $st->execute([(int) Http::g('id')]);
        $d = $st->fetch();
        if (!$d || !$u->podeVer($d['morador_id'] !== null ? (int) $d['morador_id'] : null)) {
            Http::negar();
        }
        $abs = Repositorio::caminhoAbsoluto($d['caminho']);
        if (!$abs) {
            http_response_code(404);
            exit('Arquivo não está mais disponível (prazo de retenção).');
        }
        Auditoria::registrar('documento_visualizado', 'documentos', (int) $d['id'], null, $u->id);
        $mime = $d['mime'] ?: 'application/octet-stream';
        $inline = str_starts_with($mime, 'image/') || $mime === 'application/pdf';
        header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="documento-' . (int) $d['id'] . '.' . pathinfo($abs, PATHINFO_EXTENSION) . '"');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        readfile($abs);
        exit;
    }

    public static function relatorios(): void
    {
        $u = Http::usuario();
        $mes = Http::mes(Http::g('mes'));
        $n = in_array((int) Http::g('n', '6'), [3, 6, 12], true) ? (int) Http::g('n', '6') : 6;
        $mor = self::moradorFiltro();
        $c = Relatorios::comparativo($u, $mes, $n, $mor);
        $max = max(1, ...$c['receitas'], ...$c['despesas']);

        $h = '<form class="filtros" method="get"><input type="hidden" name="p" value="relatorios"><input type="month" name="mes" value="' . $mes . '">'
            . V::select('n', [3 => '3 meses', 6 => '6 meses', 12 => '12 meses'], $n)
            . (count(self::moradoresVisiveis()) > 1 ? V::select('morador', self::moradoresVisiveis(), $mor, 'Toda a família') : '')
            . '<button class="secundario">Ver</button></form>';

        $h .= '<div class="card"><h3>Receitas × despesas</h3><div class="colunas">';
        foreach ($c['meses'] as $i => $m) {
            $h .= '<div class="coluna"><div class="pares"><i class="rec" data-alt="' . round($c['receitas'][$i] / $max * 100) . '" title="Receitas ' . V::moeda($c['receitas'][$i]) . '"></i>'
                . '<i class="desp" data-alt="' . round($c['despesas'][$i] / $max * 100) . '" title="Despesas ' . V::moeda($c['despesas'][$i]) . '"></i></div>'
                . '<span>' . V::mesCurto($m) . '</span></div>';
        }
        $h .= '</div><p class="legenda"><i class="rec"></i> Receitas <i class="desp"></i> Despesas</p></div>';

        $h .= '<div class="card"><h3>Comparativo mensal</h3><div class="rolagem"><table class="comparativo"><thead><tr><th></th>';
        foreach ($c['meses'] as $m) {
            $h .= '<th class="num">' . V::mesCurto($m) . '</th>';
        }
        $h .= '<th class="num">Média</th></tr></thead><tbody>';
        $linha = static function (string $rotulo, array $vals, string $classe = '') use ($n): string {
            $r = '<tr class="' . $classe . '"><td>' . V::e($rotulo) . '</td>';
            foreach ($vals as $v) {
                $r .= '<td class="num">' . ($v != 0 ? V::moeda($v) : '<span class="mini">—</span>') . '</td>';
            }
            return $r . '<td class="num">' . V::moeda(array_sum($vals) / $n) . '</td></tr>';
        };
        $h .= $linha('Receitas', $c['receitas'], 'total pos') . $linha('Despesas', $c['despesas'], 'total') . $linha('Saldo', $c['saldo'], 'total');
        foreach ($c['categorias'] as $cat => $vals) {
            $h .= $linha($cat, $vals);
        }
        $h .= '</tbody></table></div>';
        // Variação do último mês contra a média dos anteriores
        if ($n > 1) {
            $ult = end($c['despesas']);
            $media = array_sum(array_slice($c['despesas'], 0, -1)) / ($n - 1);
            if ($media > 0) {
                $var = round(($ult - $media) / $media * 100);
                $h .= '<p class="mini">Despesas de ' . V::nomeMes($mes) . ' estão ' . abs($var) . '% ' . ($var >= 0 ? 'acima' : 'abaixo') . ' da média dos meses anteriores.</p>';
            }
        }
        $h .= '<p><a class="btn secundario" href="?p=csv&ini=' . $c['meses'][0] . '&mes=' . $mes . '">Exportar lançamentos do período (CSV)</a></p></div>';
        V::pagina('Relatórios', $h);
    }

    public static function csv(): void
    {
        $u = Http::usuario();
        $mes = Http::mes(Http::g('mes'));
        $ini = Http::mes(Http::g('ini', $mes)) . '-01';
        [, $fim] = Relatorios::intervalo($mes);
        Auditoria::registrar('relatorio_exportado', null, null, ['de' => $ini, 'ate' => $fim], $u->id);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="lancamentos-' . substr($ini, 0, 7) . '-a-' . $mes . '.csv"');
        echo Relatorios::csv($u, $ini, $fim);
        exit;
    }

    public static function cartoes(): void
    {
        $u = Http::usuario();
        $mes = Http::mes(Http::g('mes'));
        if (Http::post()) {
            Http::exigirPost();
            $acao = Http::p('acao');
            if ($acao === 'novo' && $u->papel !== 'leitura') {
                $mor = Http::p('morador_id') !== '' ? (int) Http::p('morador_id') : null;
                if (!$u->podeEditar($mor)) {
                    Http::negar();
                }
                App::db()->prepare('INSERT INTO cartoes (morador_id, nome, final4, dia_fechamento, dia_vencimento, limite) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$mor, Http::p('nome'), substr(Util::soDigitos(Http::p('final4')), -4) ?: null,
                        max(1, min(31, (int) Http::p('dia_fechamento'))), max(1, min(31, (int) Http::p('dia_vencimento'))), Util::numero(Http::p('limite'))]);
                Auditoria::registrar('cartao_criado', 'cartoes', (int) App::db()->lastInsertId(), ['nome' => Http::p('nome')], $u->id);
                Http::aviso('Cartão cadastrado.');
            } elseif ($acao === 'pagar') {
                $c = Cartoes::buscar((int) Http::p('cartao_id'));
                if (!$c || !$u->podeEditar($c['morador_id'] !== null ? (int) $c['morador_id'] : null)) {
                    Http::negar();
                }
                $f = Cartoes::fatura((int) $c['id'], Http::mes(Http::p('mes')));
                Cartoes::pagarFatura((int) $c['id'], Http::mes(Http::p('mes')), $f['total'], date('Y-m-d'), $u->id);
                Http::aviso('Fatura marcada como paga.');
            }
            Http::ir("?p=cartoes&mes=$mes");
        }
        $h = self::navMes($mes, 'cartoes') . '<p class="mini centro">Faturas com vencimento em ' . V::nomeMes($mes) . '</p><div class="grade2">';
        $alguma = false;
        foreach (App::db()->query('SELECT c.*, m.nome AS morador FROM cartoes c LEFT JOIN moradores m ON m.id = c.morador_id WHERE c.ativo = 1 ORDER BY c.nome')->fetchAll() as $c) {
            if (!$u->podeVer($c['morador_id'] !== null ? (int) $c['morador_id'] : null)) {
                continue;
            }
            $alguma = true;
            $f = Cartoes::fatura((int) $c['id'], $mes);
            $venc = Cartoes::dataVencimento($mes, (int) $c['dia_vencimento']);
            $h .= '<div class="card"><div class="topo"><h3>' . V::e($c['nome']) . ($c['final4'] ? ' <span class="mini">•••• ' . V::e($c['final4']) . '</span>' : '') . '</h3>'
                . ($f['paga'] ? '<span class="tag">paga em ' . V::data($f['paga']['pago_em']) . '</span>' : '<span class="tag aberto">vence ' . V::data($venc) . '</span>') . '</div>'
                . '<p class="mini">' . V::e($c['morador'] ?? 'Casa') . ' · fecha dia ' . (int) $c['dia_fechamento'] . ', vence dia ' . (int) $c['dia_vencimento'] . '</p>'
                . '<p class="grande">' . V::moeda($f['total']) . '</p>'
                . ($c['limite'] ? '<p class="mini">Limite ' . V::moeda($c['limite']) . '</p>' : '');
            if ($f['itens']) {
                $h .= '<details><summary>' . count($f['itens']) . ' compra(s)</summary><table>';
                foreach ($f['itens'] as $i) {
                    $h .= '<tr><td>' . date('d/m', strtotime($i['data'])) . '</td><td><a href="?p=editar&id=' . (int) $i['id'] . '">' . V::e($i['estabelecimento'] ?: $i['descricao'])
                        . '</a>' . ((int) $i['parcelas'] > 1 ? ' <span class="mini">' . $i['parcela'] . '/' . $i['parcelas'] . '</span>' : '') . '</td><td class="num">' . V::moeda($i['valor']) . '</td></tr>';
                }
                $h .= '</table></details>';
            }
            if (!$f['paga'] && $f['total'] > 0 && $u->podeEditar($c['morador_id'] !== null ? (int) $c['morador_id'] : null)) {
                $h .= '<form method="post">' . Http::csrf() . '<input type="hidden" name="acao" value="pagar"><input type="hidden" name="cartao_id" value="' . (int) $c['id'] . '">'
                    . '<input type="hidden" name="mes" value="' . $mes . '"><button class="secundario" data-confirmar="Marcar a fatura de ' . V::moeda($f['total']) . ' como paga?">Marcar fatura como paga</button></form>';
            }
            $h .= '</div>';
        }
        $h .= '</div>' . (!$alguma ? '<div class="card"><p>Nenhum cartão cadastrado.</p></div>' : '');
        if ($u->papel !== 'leitura') {
            $ms = [];
            foreach (Moradores::listar(true) as $m) {
                if ($u->podeEditar((int) $m['id'])) {
                    $ms[$m['id']] = $m['nome'];
                }
            }
            $h .= '<form method="post" class="card form">' . Http::csrf() . '<input type="hidden" name="acao" value="novo"><h3>Novo cartão</h3><div class="grade2">'
                . '<label>Nome<input name="nome" required maxlength="60" placeholder="Ex.: Nubank Thiago"></label>'
                . '<label>Final do cartão<input name="final4" maxlength="4" inputmode="numeric"></label>'
                . '<label>Dia do fechamento<input type="number" name="dia_fechamento" min="1" max="31" required></label>'
                . '<label>Dia do vencimento<input type="number" name="dia_vencimento" min="1" max="31" required></label>'
                . '<label>Titular' . V::select('morador_id', $ms, $u->moradorId, 'Casa') . '</label>'
                . '<label>Limite (opcional)<input name="limite" inputmode="decimal"></label></div><button>Cadastrar</button></form>';
        }
        V::pagina('Cartões', $h);
    }
}
