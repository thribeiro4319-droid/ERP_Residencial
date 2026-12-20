<?php

declare(strict_types=1);

use Erp\App;
use Erp\Lancamentos;
use Erp\Sefaz;
use Erp\Util;

require __DIR__ . '/bootstrap.php';

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

$db = App::db();
$p = (string) ($_GET['p'] ?? 'painel');
$e = [Util::class, 'e'];

function csrf(): string
{
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}

function exigirPost(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Requisição inválida');
    }
}

function ir(string $url): never
{
    header('Location: ' . $url);
    exit;
}

// ---------- Login ----------
if ($p === 'sair') {
    session_destroy();
    ir('?p=login');
}
if (empty($_SESSION['logado'])) {
    $erro = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $hash = App::config('app')['senha_hash'] ?? '';
        if ($hash !== '' && password_verify((string) ($_POST['senha'] ?? ''), $hash)) {
            session_regenerate_id(true);
            $_SESSION['logado'] = true;
            ir('?p=painel');
        }
        sleep(1);
        $erro = 'Senha incorreta';
    }
    layout('Entrar', '<form method="post" class="card login"><img src="assets/logo.jpg" alt="ERP Residencial Família Ribeiro">'
        . ($erro ? '<p class="erro">' . $erro . '</p>' : '')
        . '<input type="password" name="senha" placeholder="Senha" autofocus required><button>Entrar</button></form>', false);
    exit;
}

// ---------- Ações ----------
if ($p === 'salvar') {
    exigirPost();
    $dados = [
        Util::data($_POST['data'] ?? '') ?? date('Y-m-d'),
        trim((string) $_POST['estabelecimento']) ?: null,
        trim((string) $_POST['descricao']) ?: null,
        Util::numero($_POST['valor'] ?? '') ?? 0,
        ($_POST['categoria_id'] ?? '') !== '' ? (int) $_POST['categoria_id'] : null,
        'confirmado',
    ];
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0) {
        $db->prepare('UPDATE lancamentos SET data=?, estabelecimento=?, descricao=?, valor=?, categoria_id=?, status=? WHERE id=?')
            ->execute([...$dados, $id]);
    } else {
        $db->prepare('INSERT INTO lancamentos (data, estabelecimento, descricao, valor, categoria_id, status, origem) VALUES (?,?,?,?,?,?,"manual")')
            ->execute($dados);
    }
    ir('?p=painel&mes=' . substr($dados[0], 0, 7));
}
if ($p === 'excluir') {
    exigirPost();
    $db->prepare('DELETE FROM lancamentos WHERE id = ?')->execute([(int) $_POST['id']]);
    ir('?p=painel');
}
if ($p === 'categoria') {
    exigirPost();
    $nome = trim((string) $_POST['nome']);
    if ($nome !== '') {
        $db->prepare('INSERT IGNORE INTO categorias (nome, palavras_chave) VALUES (?, ?)')
            ->execute([$nome, trim((string) $_POST['palavras_chave']) ?: null]);
    }
    ir('?p=categorias');
}
if ($p === 'arquivo') {
    $st = $db->prepare('SELECT arquivo FROM lancamentos WHERE id = ?');
    $st->execute([(int) ($_GET['id'] ?? 0)]);
    $rel = (string) $st->fetchColumn();
    $base = realpath(App::raiz() . '/storage/arquivos');
    $abs = $rel !== '' ? realpath($base . '/' . $rel) : false;
    if (!$abs || !str_starts_with($abs, $base . DIRECTORY_SEPARATOR)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . (mime_content_type($abs) ?: 'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    readfile($abs);
    exit;
}

// ---------- Páginas ----------
$categorias = Lancamentos::categorias();

if ($p === 'editar') {
    $l = ['id' => 0, 'data' => date('Y-m-d'), 'estabelecimento' => '', 'descricao' => '', 'valor' => '', 'categoria_id' => null, 'arquivo' => null, 'chave_acesso' => null];
    $itens = [];
    if (!empty($_GET['id'])) {
        $st = $db->prepare('SELECT * FROM lancamentos WHERE id = ?');
        $st->execute([(int) $_GET['id']]);
        $l = $st->fetch() ?: $l;
        $st = $db->prepare('SELECT * FROM itens WHERE lancamento_id = ?');
        $st->execute([(int) $l['id']]);
        $itens = $st->fetchAll();
    }
    $opts = '<option value="">—</option>';
    foreach ($categorias as $c) {
        $opts .= '<option value="' . $c['id'] . '"' . ((int) $l['categoria_id'] === (int) $c['id'] ? ' selected' : '') . '>' . $e($c['nome']) . '</option>';
    }
    $h = '<form method="post" action="?p=salvar" class="card form">' . csrf()
        . '<h2>' . ($l['id'] ? 'Editar lançamento' : 'Novo lançamento') . '</h2>'
        . '<input type="hidden" name="id" value="' . (int) $l['id'] . '">'
        . '<label>Data<input type="date" name="data" value="' . $e($l['data']) . '" required></label>'
        . '<label>Estabelecimento<input name="estabelecimento" value="' . $e($l['estabelecimento']) . '"></label>'
        . '<label>Descrição<input name="descricao" value="' . $e($l['descricao']) . '"></label>'
        . '<label>Valor (R$)<input name="valor" inputmode="decimal" value="' . $e($l['valor'] !== '' ? number_format((float) $l['valor'], 2, ',', '') : '') . '" required></label>'
        . '<label>Categoria<select name="categoria_id">' . $opts . '</select></label>'
        . ($l['chave_acesso'] ? '<p class="mini">Chave: ' . $e($l['chave_acesso']) . '</p>' : '')
        . ($l['arquivo'] ? '<p><a href="?p=arquivo&id=' . (int) $l['id'] . '" target="_blank">Ver arquivo recebido</a></p>' : '')
        . '<button>Salvar</button></form>';
    if ($itens) {
        $h .= '<div class="card"><h3>Itens</h3><table><tr><th>Item</th><th>Qtd</th><th>Total</th></tr>';
        foreach ($itens as $i) {
            $h .= '<tr><td>' . $e($i['descricao']) . '</td><td>' . (float) $i['quantidade'] . '</td><td>' . Util::moeda((float) $i['valor_total']) . '</td></tr>';
        }
        $h .= '</table></div>';
    }
    if ($l['id']) {
        $h .= '<form method="post" action="?p=excluir" class="excluir">' . csrf() . '<input type="hidden" name="id" value="' . (int) $l['id'] . '"><button class="perigo">Excluir lançamento</button></form>';
    }
    layout('Lançamento', $h);
    exit;
}

if ($p === 'categorias') {
    $h = '<div class="card"><h2>Categorias</h2><table><tr><th>Nome</th><th>Palavras-chave</th></tr>';
    foreach ($categorias as $c) {
        $h .= '<tr><td>' . $e($c['nome']) . '</td><td class="mini">' . $e($c['palavras_chave']) . '</td></tr>';
    }
    $h .= '</table></div><form method="post" action="?p=categoria" class="card form">' . csrf()
        . '<h3>Nova categoria</h3><label>Nome<input name="nome" required></label>'
        . '<label>Palavras-chave (separadas por vírgula)<input name="palavras_chave"></label><button>Adicionar</button></form>';
    layout('Categorias', $h);
    exit;
}

if ($p === 'whatsapp') {
    $linhas = $db->query('SELECT * FROM whatsapp_fila ORDER BY id DESC LIMIT 50')->fetchAll();
    $h = '<div class="card"><h2>Mensagens recebidas</h2><table><tr><th>Quando</th><th>De</th><th>Tipo</th><th>Situação</th><th></th></tr>';
    foreach ($linhas as $r) {
        $h .= '<tr><td>' . date('d/m H:i', strtotime($r['criado_em'])) . '</td><td>' . $e($r['remetente']) . '</td><td>' . $e($r['tipo'])
            . '</td><td><span class="tag ' . $e($r['status']) . '">' . $e($r['status']) . '</span> <span class="mini">' . $e($r['erro']) . '</span></td><td>'
            . ($r['lancamento_id'] ? '<a href="?p=editar&id=' . (int) $r['lancamento_id'] . '">abrir</a>' : '') . '</td></tr>';
    }
    layout('WhatsApp', $h . '</table></div>');
    exit;
}

// Painel
$mes = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['mes'] ?? '')) ? $_GET['mes'] : date('Y-m');
$ini = "$mes-01";
$fim = date('Y-m-t', strtotime($ini));

$st = $db->prepare('SELECT l.*, c.nome AS categoria FROM lancamentos l LEFT JOIN categorias c ON c.id = l.categoria_id
                    WHERE l.data BETWEEN ? AND ? ORDER BY l.data DESC, l.id DESC');
$st->execute([$ini, $fim]);
$lancs = $st->fetchAll();

$total = 0.0;
$porCat = [];
foreach ($lancs as $l) {
    $total += (float) $l['valor'];
    $porCat[$l['categoria'] ?? 'Sem categoria'] = ($porCat[$l['categoria'] ?? 'Sem categoria'] ?? 0) + (float) $l['valor'];
}
arsort($porCat);
$pendentes = (int) $db->query("SELECT COUNT(*) FROM lancamentos WHERE status = 'pendente'")->fetchColumn();
$cert = Sefaz::statusCertificado();
$ctl = $db->query('SELECT * FROM sefaz_controle WHERE id = 1')->fetch();

$anterior = date('Y-m', strtotime("$ini -1 month"));
$proximo = date('Y-m', strtotime("$ini +1 month"));
$nomeMes = ['01' => 'Janeiro', '02' => 'Fevereiro', '03' => 'Março', '04' => 'Abril', '05' => 'Maio', '06' => 'Junho',
    '07' => 'Julho', '08' => 'Agosto', '09' => 'Setembro', '10' => 'Outubro', '11' => 'Novembro', '12' => 'Dezembro'][substr($mes, 5, 2)] . ' de ' . substr($mes, 0, 4);

$h = '<div class="mesnav"><a href="?mes=' . $anterior . '">‹</a><h2>' . $nomeMes . '</h2><a href="?mes=' . $proximo . '">›</a></div>';
$h .= '<div class="kpis"><div class="card kpi"><span>Total do mês</span><strong>' . Util::moeda($total) . '</strong></div>'
    . '<div class="card kpi"><span>Lançamentos</span><strong>' . count($lancs) . '</strong></div>'
    . '<div class="card kpi' . ($pendentes ? ' alerta' : '') . '"><span>Para conferir</span><strong>' . $pendentes . '</strong></div>'
    . '<div class="card kpi' . ($cert === null || $cert['dias'] < 30 ? ' alerta' : '') . '"><span>Certificado A1</span><strong>'
    . ($cert ? ($cert['dias'] >= 0 ? 'vence em ' . $cert['dias'] . ' dias' : 'VENCIDO') : 'não configurado') . '</strong>'
    . '<small>' . $e($ctl['ultimo_status'] ? 'SEFAZ: ' . $ctl['ultimo_status'] : 'SEFAZ ainda não consultada') . '</small></div></div>';

if ($porCat) {
    $h .= '<div class="card"><h3>Por categoria</h3>';
    foreach (array_filter($porCat) as $nome => $v) {
        $pct = $total > 0 ? round($v / $total * 100) : 0;
        $h .= '<div class="barra"><span>' . $e($nome) . '</span><div><i style="width:' . $pct . '%"></i></div><b>' . Util::moeda($v) . '</b></div>';
    }
    $h .= '</div>';
}

$origemIcone = ['manual' => 'Manual', 'whatsapp' => 'WhatsApp', 'sefaz' => 'SEFAZ'];
$h .= '<div class="card"><div class="topo"><h3>Lançamentos</h3><a class="btn" href="?p=editar">+ Novo</a></div><table>'
    . '<tr><th>Data</th><th>Onde</th><th>Categoria</th><th>Origem</th><th class="num">Valor</th></tr>';
foreach ($lancs as $l) {
    $h .= '<tr' . ($l['status'] === 'pendente' ? ' class="pendente"' : '') . '><td>' . date('d/m', strtotime($l['data'])) . '</td>'
        . '<td><a href="?p=editar&id=' . (int) $l['id'] . '">' . $e($l['estabelecimento'] ?: ($l['descricao'] ?: '(sem nome)')) . '</a>'
        . ($l['status'] === 'pendente' ? ' <span class="tag erro">conferir</span>' : '') . '</td>'
        . '<td>' . $e($l['categoria']) . '</td><td class="mini">' . $origemIcone[$l['origem']] . '</td>'
        . '<td class="num">' . Util::moeda((float) $l['valor']) . '</td></tr>';
}
if (!$lancs) {
    $h .= '<tr><td colspan="5" class="mini">Nenhum lançamento neste mês.</td></tr>';
}
layout('Painel', $h . '</table></div>');

// ---------- Layout ----------
function layout(string $titulo, string $conteudo, bool $menu = true): void
{
    $app = Util::e(App::config('app')['nome'] ?? 'ERP Residencial');
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . Util::e($titulo) . ' · ' . $app . '</title><meta name="theme-color" content="#0c1621"><link rel="stylesheet" href="assets/estilo.css"></head><body>'
        . ($menu ? '<header><a href="?p=painel" class="logo"><img src="assets/logo-pequeno.jpg" alt="' . $app . '"></a>' : '')
        . ($menu ? '<nav><a href="?p=painel">Painel</a><a href="?p=editar">Novo</a><a href="?p=categorias">Categorias</a><a href="?p=whatsapp">WhatsApp</a><a href="?p=sair">Sair</a></nav></header>' : '')
        . '<main>' . $conteudo . '</main></body></html>';
}
