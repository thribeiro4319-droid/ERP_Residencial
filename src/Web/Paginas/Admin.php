<?php

declare(strict_types=1);

namespace Erp\Web\Paginas;

use Erp\Auth\Autenticacao;
use Erp\Cadastro\Moradores;
use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Core\Cofre;
use Erp\Fiscal\Certificados;
use Erp\Fiscal\DistribuicaoNFe;
use Erp\Fiscal\DistribuicaoNFSe;
use Erp\Web\Http;
use Erp\Web\Visao as V;

/** Telas de administração: só para o papel "admin". */
final class Admin
{
    private static function exigirAdmin(): void
    {
        if (!Http::usuario()?->admin()) {
            Http::negar();
        }
    }

    // ---------------- Moradores e usuários ----------------

    public static function moradores(): void
    {
        self::exigirAdmin();
        $u = Http::usuario();
        if (Http::post()) {
            Http::exigirPost();
            try {
                Moradores::salvar((int) Http::p('id') ?: null, [
                    'nome' => (string) Http::p('nome'), 'cpf' => Http::p('cpf'), 'whatsapp' => Http::p('whatsapp'), 'email' => Http::p('email'),
                    'uf' => Http::p('uf'), 'autoriza_busca_fiscal' => !empty($_POST['autoriza_busca_fiscal']), 'ativo' => !empty($_POST['ativo']),
                ], $u->id);
                Http::aviso('Morador salvo.');
            } catch (\Throwable $e) {
                Http::aviso(str_contains($e->getMessage(), 'Duplicate') ? 'CPF ou WhatsApp já cadastrado para outro morador.' : $e->getMessage(), 'erro');
            }
            Http::ir('?p=moradores');
        }
        $editar = Http::g('id') ? Moradores::buscar((int) Http::g('id')) : null;
        $h = '<div class="card"><div class="topo"><h2>Moradores</h2><a class="btn secundario" href="?p=usuarios">Usuários e acessos</a></div><div class="rolagem"><table>'
            . '<tr><th>Nome</th><th>CPF</th><th>WhatsApp</th><th>Busca fiscal</th><th></th></tr>';
        foreach (Moradores::listar() as $m) {
            $h .= '<tr' . ($m['ativo'] ? '' : ' class="cancelado"') . '><td>' . V::e($m['nome']) . '</td><td>' . ($m['cpf'] ? Certificados::mascarar($m['cpf']) : '—') . '</td>'
                . '<td>' . V::e($m['whatsapp'] ?? '—') . '</td><td>' . ($m['autoriza_busca_fiscal'] ? 'autorizada' : 'não') . '</td>'
                . '<td><a href="?p=moradores&id=' . (int) $m['id'] . '">editar</a> · <a href="?p=lgpd&id=' . (int) $m['id'] . '">exportar dados</a></td></tr>';
        }
        $m = $editar ?? ['id' => 0, 'nome' => '', 'cpf' => '', 'whatsapp' => '', 'email' => '', 'uf' => 'SP', 'autoriza_busca_fiscal' => 0, 'ativo' => 1];
        $h .= '</table></div></div><form method="post" class="card form">' . Http::csrf() . '<input type="hidden" name="id" value="' . (int) $m['id'] . '">'
            . '<h3>' . ($m['id'] ? 'Editar ' . V::e($m['nome']) : 'Novo morador') . '</h3><div class="grade2">'
            . '<label>Nome<input name="nome" required maxlength="120" value="' . V::e($m['nome']) . '"></label>'
            . '<label>CPF<input name="cpf" inputmode="numeric" value="' . V::e($m['cpf']) . '"></label>'
            . '<label>WhatsApp (com DDD)<input name="whatsapp" inputmode="tel" placeholder="11 98765-4321" value="' . V::e($m['whatsapp']) . '"></label>'
            . '<label>E-mail<input type="email" name="email" value="' . V::e($m['email']) . '"></label>'
            . '<label>UF<input name="uf" maxlength="2" value="' . V::e($m['uf']) . '"></label></div>'
            . '<label class="check"><input type="checkbox" name="autoriza_busca_fiscal" value="1"' . ($m['autoriza_busca_fiscal'] ? ' checked' : '') . '> '
            . 'O morador autoriza buscar na SEFAZ e no ADN as notas emitidas para o CPF dele (LGPD)</label>'
            . '<label class="check"><input type="checkbox" name="ativo" value="1"' . ($m['ativo'] ? ' checked' : '') . '> Ativo</label><button>Salvar</button></form>';
        V::pagina('Moradores', $h);
    }

    public static function lgpd(): void
    {
        self::exigirAdmin();
        $id = (int) Http::g('id');
        Auditoria::registrar('dados_exportados_lgpd', 'moradores', $id, null, Http::usuario()->id);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="dados-morador-' . $id . '.json"');
        echo json_encode(Moradores::exportarDados($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function usuarios(): void
    {
        self::exigirAdmin();
        $eu = Http::usuario();
        $db = App::db();
        if (Http::post()) {
            Http::exigirPost();
            $acao = Http::p('acao');
            try {
                if ($acao === 'novo') {
                    Autenticacao::criarUsuario((string) Http::p('nome'), (string) Http::p('email'), (string) ($_POST['senha'] ?? ''), (string) Http::p('papel'),
                        Http::p('morador_id') !== '' ? (int) Http::p('morador_id') : null, $eu->id);
                    Http::aviso('Usuário criado. No primeiro acesso ele vai cadastrar a verificação em duas etapas.');
                } elseif ($acao === 'permissao') {
                    $uid = (int) Http::p('usuario_id');
                    $mid = (int) Http::p('morador_id');
                    if (Http::p('nivel') === 'remover') {
                        $db->prepare('DELETE FROM permissoes WHERE usuario_id = ? AND morador_id = ?')->execute([$uid, $mid]);
                    } else {
                        $db->prepare('INSERT INTO permissoes (usuario_id, morador_id, nivel, concedido_por) VALUES (?, ?, ?, ?)
                                       ON DUPLICATE KEY UPDATE nivel = VALUES(nivel), concedido_por = VALUES(concedido_por)')
                            ->execute([$uid, $mid, Http::p('nivel') === 'editar' ? 'editar' : 'ver', $eu->id]);
                    }
                    Auditoria::registrar('permissao_alterada', 'usuarios', $uid, ['morador_id' => $mid, 'nivel' => Http::p('nivel')], $eu->id);
                    Http::aviso('Permissão atualizada.');
                } elseif ($acao === 'resetar_mfa') {
                    $uid = (int) Http::p('usuario_id');
                    $db->prepare('UPDATE usuarios SET mfa_ativo = 0, mfa_segredo_cripto = NULL WHERE id = ?')->execute([$uid]);
                    Auditoria::registrar('mfa_resetado', 'usuarios', $uid, null, $eu->id);
                    Http::aviso('No próximo login o usuário cadastra o autenticador de novo.');
                } elseif ($acao === 'ativo') {
                    $uid = (int) Http::p('usuario_id');
                    if ($uid !== $eu->id) {
                        $db->prepare('UPDATE usuarios SET ativo = 1 - ativo WHERE id = ?')->execute([$uid]);
                        Auditoria::registrar('usuario_ativo_alterado', 'usuarios', $uid, null, $eu->id);
                    }
                } elseif ($acao === 'senha') {
                    Autenticacao::trocarSenha((int) Http::p('usuario_id'), (string) ($_POST['senha'] ?? ''), $eu->id);
                    Http::aviso('Senha redefinida.');
                }
            } catch (\Throwable $e) {
                Http::aviso(str_contains($e->getMessage(), 'Duplicate') ? 'Já existe usuário com este e-mail.' : $e->getMessage(), 'erro');
            }
            Http::ir('?p=usuarios');
        }
        $moradores = array_column(Moradores::listar(), 'nome', 'id');
        $papeis = ['admin' => 'Administrador (vê tudo)', 'morador' => 'Morador (vê o que é dele)', 'leitura' => 'Somente leitura'];
        $h = '<div class="card"><h2>Usuários</h2><div class="rolagem"><table><tr><th>Nome</th><th>Papel</th><th>Morador</th><th>MFA</th><th>Último acesso</th><th>Acesso a outros moradores</th><th></th></tr>';
        foreach ($db->query('SELECT * FROM usuarios ORDER BY nome')->fetchAll() as $us) {
            $perms = $db->prepare('SELECT p.morador_id, p.nivel, m.nome FROM permissoes p JOIN moradores m ON m.id = p.morador_id WHERE p.usuario_id = ?');
            $perms->execute([$us['id']]);
            $lista = implode(', ', array_map(fn ($p) => V::e($p['nome']) . ' (' . $p['nivel'] . ')', $perms->fetchAll())) ?: '—';
            $h .= '<tr' . ($us['ativo'] ? '' : ' class="cancelado"') . '><td>' . V::e($us['nome']) . '<br><span class="mini">' . V::e($us['email']) . '</span></td>'
                . '<td>' . V::e($us['papel']) . '</td><td>' . V::e($moradores[$us['morador_id']] ?? '—') . '</td><td>' . ($us['mfa_ativo'] ? 'ativo' : 'pendente') . '</td>'
                . '<td class="mini">' . ($us['ultimo_login'] ? date('d/m/Y H:i', strtotime($us['ultimo_login'])) : 'nunca') . '</td><td class="mini">' . ($us['papel'] === 'admin' ? 'todos' : $lista) . '</td>'
                . '<td><form method="post" class="inline">' . Http::csrf() . '<input type="hidden" name="usuario_id" value="' . (int) $us['id'] . '">'
                . '<button name="acao" value="resetar_mfa" class="link" data-confirmar="Resetar o MFA deste usuário?">resetar MFA</button>'
                . ((int) $us['id'] !== $eu->id ? ' · <button name="acao" value="ativo" class="link">' . ($us['ativo'] ? 'desativar' : 'reativar') . '</button>' : '') . '</form></td></tr>';
        }
        $usuarios = array_column($db->query("SELECT id, nome FROM usuarios WHERE papel <> 'admin' ORDER BY nome")->fetchAll(), 'nome', 'id');
        $h .= '</table></div></div><div class="grade2"><form method="post" class="card form">' . Http::csrf() . '<input type="hidden" name="acao" value="novo"><h3>Novo usuário</h3>'
            . '<label>Nome<input name="nome" required></label><label>E-mail<input type="email" name="email" required></label>'
            . '<label>Senha inicial (mín. 10, letras e números)<input type="password" name="senha" required minlength="10" autocomplete="new-password"></label>'
            . '<label>Papel' . V::select('papel', $papeis, 'morador') . '</label><label>É o morador' . V::select('morador_id', $moradores, null, '—') . '</label><button>Criar</button></form>'
            . '<form method="post" class="card form">' . Http::csrf() . '<input type="hidden" name="acao" value="permissao"><h3>Autorizar acesso aos dados de outro morador</h3>'
            . '<p class="mini">Sem autorização, cada usuário só vê os próprios lançamentos e os da casa.</p>'
            . '<label>Usuário' . V::select('usuario_id', $usuarios, null) . '</label><label>Pode acessar os dados de' . V::select('morador_id', $moradores, null) . '</label>'
            . '<label>Nível' . V::select('nivel', ['ver' => 'Só ver', 'editar' => 'Ver e editar', 'remover' => 'Remover acesso'], 'ver') . '</label><button>Salvar</button></form>'
            . '<form method="post" class="card form">' . Http::csrf() . '<input type="hidden" name="acao" value="senha"><h3>Redefinir senha</h3>'
            . '<label>Usuário' . V::select('usuario_id', array_column($db->query('SELECT id, nome FROM usuarios ORDER BY nome')->fetchAll(), 'nome', 'id'), null) . '</label>'
            . '<label>Nova senha<input type="password" name="senha" required minlength="10" autocomplete="new-password"></label><button>Redefinir</button></form></div>';
        V::pagina('Usuários', $h);
    }

    // ---------------- Certificados e sincronização fiscal ----------------

    public static function certificados(): void
    {
        self::exigirAdmin();
        $u = Http::usuario();
        if (Http::post()) {
            Http::exigirPost();
            $acao = Http::p('acao');
            try {
                if ($acao === 'importar') {
                    $arq = $_FILES['pfx'] ?? null;
                    if (!$arq || $arq['error'] !== UPLOAD_ERR_OK || $arq['size'] > 50000) {
                        throw new \InvalidArgumentException('Envie o arquivo .pfx ou .p12 do certificado A1.');
                    }
                    $pfx = (string) file_get_contents($arq['tmp_name']);
                    @unlink($arq['tmp_name']);
                    Certificados::importar((int) Http::p('morador_id'), $pfx, (string) ($_POST['senha'] ?? ''), $u->id);
                    Http::aviso('Certificado importado e guardado criptografado.');
                } elseif ($acao === 'desativar') {
                    Certificados::desativar((int) Http::p('id'), $u->id);
                    Http::aviso('Certificado desativado.');
                } elseif ($acao === 'sincronizar') {
                    $mid = (int) Http::p('morador_id');
                    $amb = (int) App::opcao('fiscal_ambiente', '2');
                    App::db()->prepare('UPDATE nsu_controle SET bloqueado_ate = NULL WHERE morador_id = ? AND falhas_seguidas > 0')->execute([$mid]);
                    $r1 = (new DistribuicaoNFe())->sincronizar($mid, $amb);
                    $msg = "NF-e: {$r1['status']} ({$r1['novos']} novas).";
                    if (App::opcao('nfse_ativa', '1') === '1') {
                        $r2 = (new DistribuicaoNFSe())->sincronizar($mid, $amb);
                        $msg .= " NFS-e: {$r2['status']} ({$r2['novos']} novas).";
                    }
                    Http::aviso($msg);
                }
            } catch (\Throwable $e) {
                Http::aviso($e->getMessage(), 'erro');
            }
            Http::ir('?p=certificados');
        }
        $amb = (int) App::opcao('fiscal_ambiente', '2');
        $h = '<div class="aviso ' . ($amb === 1 ? 'ok' : 'erro') . '">Ambiente fiscal: <b>' . ($amb === 1 ? 'PRODUÇÃO' : 'HOMOLOGAÇÃO (teste)') . '</b>. '
            . 'Troque em Configurações depois de validar em homologação.</div>';
        $h .= '<div class="card"><h2>Certificados A1</h2><div class="rolagem"><table><tr><th>Morador</th><th>Titular</th><th>Documento</th><th>Validade</th><th></th></tr>';
        foreach (Certificados::listar() as $c) {
            $h .= '<tr' . ($c['ativo'] ? '' : ' class="cancelado"') . '><td>' . V::e($c['morador']) . '</td><td class="mini">' . V::e($c['titular']) . '</td><td>' . V::e($c['documento']) . '</td>'
                . '<td>' . V::data($c['valido_ate']) . ' <span class="tag' . ($c['dias'] < 30 ? ' erro' : '') . '">' . ($c['dias'] >= 0 ? $c['dias'] . ' dias' : 'vencido') . '</span></td><td>'
                . ($c['ativo'] ? '<form method="post" class="inline">' . Http::csrf() . '<input type="hidden" name="id" value="' . (int) $c['id'] . '"><button class="link" name="acao" value="desativar" data-confirmar="Desativar este certificado?">desativar</button></form>' : 'inativo')
                . '</td></tr>';
        }
        $h .= '</table></div></div>';

        $h .= '<div class="card"><h3>Busca de notas fiscais</h3><div class="rolagem"><table><tr><th>Morador</th><th>Serviço</th><th>Último NSU</th><th>Última consulta</th><th>Situação</th><th></th></tr>';
        $st = App::db()->prepare('SELECT n.*, m.nome FROM nsu_controle n JOIN moradores m ON m.id = n.morador_id WHERE n.ambiente = ? ORDER BY m.nome, n.servico');
        $st->execute([$amb]);
        foreach ($st->fetchAll() as $n) {
            $h .= '<tr><td>' . V::e($n['nome']) . '</td><td>' . ($n['servico'] === 'nfe' ? 'NF-e (SEFAZ)' : 'NFS-e (ADN)') . '</td><td>' . (int) $n['ult_nsu'] . '</td>'
                . '<td class="mini">' . ($n['ultima_execucao'] ? date('d/m H:i', strtotime($n['ultima_execucao'])) : '—') . '</td>'
                . '<td class="mini">' . V::e($n['ultimo_status']) . ($n['falhas_seguidas'] ? ' <span class="tag erro">' . (int) $n['falhas_seguidas'] . ' falha(s)</span>' : '') . '</td>'
                . '<td><form method="post" class="inline">' . Http::csrf() . '<input type="hidden" name="morador_id" value="' . (int) $n['morador_id'] . '"><button class="link" name="acao" value="sincronizar">buscar agora</button></form></td></tr>';
        }
        $h .= '</table></div><p class="mini">A busca automática roda de hora em hora para moradores com busca fiscal autorizada e certificado ativo. '
            . 'Cupons de mercado/farmácia (NFC-e) não são distribuídos pela SEFAZ: mande pelo WhatsApp.</p></div>';

        $mor = array_column(array_filter(Moradores::listar(true), fn ($m) => $m['cpf']), 'nome', 'id');
        $h .= '<form method="post" enctype="multipart/form-data" class="card form">' . Http::csrf() . '<input type="hidden" name="acao" value="importar"><h3>Importar certificado e-CPF A1</h3>'
            . '<p class="mini">O arquivo e a senha são guardados criptografados. A senha não aparece em lugar nenhum depois de salva. '
            . 'Cada morador precisa do próprio e-CPF: a SEFAZ só entrega as notas do CPF do certificado.</p>'
            . '<label>Morador' . V::select('morador_id', $mor, null) . '</label>'
            . '<label>Arquivo (.pfx ou .p12)<input type="file" name="pfx" accept=".pfx,.p12" required></label>'
            . '<label>Senha do certificado<input type="password" name="senha" required autocomplete="off"></label><button>Importar</button></form>';
        V::pagina('Certificados', $h);
    }

    // ---------------- WhatsApp ----------------

    public static function whatsapp(): void
    {
        self::exigirAdmin();
        $db = App::db();
        $status = '';
        if (App::opcao('whatsapp_provedor', 'waha') === 'waha') {
            $waha = new \Erp\WhatsApp\Waha();
            if (Http::post()) {
                Http::exigirPost();
                try {
                    $waha->conectar(rtrim((string) App::env('ERP_URL_INTERNA', 'http://app'), '/') . '/webhook/waha.php');
                    Auditoria::registrar('whatsapp_conectar', 'whatsapp', null, [], Http::usuario()?->id);
                    Http::aviso('Sessão iniciada. Escaneie o QR Code com o celular do número do ERP.');
                } catch (\Throwable $e) {
                    Http::aviso('Não foi possível conectar: ' . $e->getMessage(), 'erro');
                }
                Http::ir('?p=whatsapp');
            }
            try {
                $sit = $waha->situacao();
                $s = $sit['status'];
                $status = '<div class="card"><h2>Número do ERP</h2><div class="aviso ' . ($s === 'WORKING' ? 'ok' : 'erro') . '">Sessão do WhatsApp: <b>' . V::e($s) . '</b>'
                    . ($sit['numero'] ? ' · número ' . V::e($sit['numero']) : '') . '</div>';
                if ($s === 'FAILED') {
                    $status .= '<p>A sessão falhou. Clique em Conectar de novo. Se continuar, confira se a VPS acessa a internet e veja o registro com <code>docker compose logs waha</code>.</p>';
                }
                if ($s === 'SCAN_QR_CODE' && ($qr = $waha->qrCode())) {
                    $status .= '<p>No celular do número do ERP: WhatsApp › Aparelhos conectados › Conectar aparelho, e aponte para o código. Ele muda a cada 20 segundos: recarregue a página se expirar.</p>'
                        . '<p class="qr"><img alt="QR Code do WhatsApp" src="data:image/png;base64,' . V::e($qr) . '"></p>';
                }
                $status .= '<form method="post">' . Http::csrf() . '<button>' . ($s === 'WORKING' ? 'Reaplicar configuração do webhook' : 'Conectar / gerar QR Code') . '</button></form></div>';
            } catch (\Throwable $e) {
                $status = '<div class="aviso erro">WAHA inacessível: ' . V::e($e->getMessage()) . '</div>';
            }
        }
        $h = $status . '<div class="card"><h2>Mensagens recebidas</h2><div class="rolagem"><table><tr><th>Quando</th><th>De</th><th>Tipo</th><th>Situação</th><th></th></tr>';
        foreach ($db->query('SELECT f.*, m.nome FROM whatsapp_fila f LEFT JOIN moradores m ON m.id = f.morador_id ORDER BY f.id DESC LIMIT 100')->fetchAll() as $r) {
            $h .= '<tr><td>' . date('d/m H:i', strtotime($r['criado_em'])) . '</td><td>' . V::e($r['nome'] ?? $r['remetente']) . '</td><td>' . V::e($r['tipo']) . '</td>'
                . '<td><span class="tag ' . V::e($r['status']) . '">' . V::e($r['status']) . '</span> <span class="mini">' . V::e($r['erro']) . '</span></td>'
                . '<td>' . ($r['lancamento_id'] ? '<a href="?p=editar&id=' . (int) $r['lancamento_id'] . '">abrir</a>' : '') . '</td></tr>';
        }
        $h .= '</table></div></div><div class="card"><h3>Confirmações enviadas</h3><div class="rolagem"><table><tr><th>Quando</th><th>Mensagem</th><th>Situação</th></tr>';
        foreach ($db->query('SELECT * FROM whatsapp_saida ORDER BY id DESC LIMIT 30')->fetchAll() as $s) {
            $h .= '<tr><td>' . date('d/m H:i', strtotime($s['criado_em'])) . '</td><td class="mini">' . nl2br(V::e($s['texto'])) . '</td>'
                . '<td><span class="tag ' . V::e($s['status']) . '">' . V::e($s['status']) . '</span> <span class="mini">' . V::e($s['erro']) . '</span></td></tr>';
        }
        V::pagina('WhatsApp', $h . '</table></div></div>');
    }

    // ---------------- Configurações, integrações, categorias e auditoria ----------------

    private const SEGREDOS = [
        'waha_api_key' => 'WAHA: chave da API (X-Api-Key)',
        'waha_hmac_key' => 'WAHA: chave HMAC do webhook',
        'anthropic_api_key' => 'IA (Claude): chave da API Anthropic',
        'meta_access_token' => 'Meta (alternativa): token de acesso',
        'meta_app_secret' => 'Meta (alternativa): chave secreta do app',
        'meta_verify_token' => 'Meta (alternativa): token de verificação do webhook',
    ];

    public static function config(): void
    {
        self::exigirAdmin();
        $u = Http::usuario();
        $db = App::db();
        if (Http::post()) {
            Http::exigirPost();
            $acao = Http::p('acao');
            if ($acao === 'opcoes') {
                $antes = (int) App::opcao('fiscal_ambiente', '2');
                foreach (['whatsapp_provedor', 'waha_url', 'waha_sessao', 'meta_phone_number_id', 'ia_modelo'] as $k) {
                    App::definirOpcao($k, Http::p($k) ?: null);
                }
                App::definirOpcao('whatsapp_confirmar', empty($_POST['whatsapp_confirmar']) ? '0' : '1');
                App::definirOpcao('nfse_ativa', empty($_POST['nfse_ativa']) ? '0' : '1');
                App::definirOpcao('fiscal_ambiente', Http::p('fiscal_ambiente') === '1' ? '1' : '2');
                App::definirOpcao('retencao_anos', (string) max(5, min(20, (int) Http::p('retencao_anos'))));
                if ($antes !== (int) App::opcao('fiscal_ambiente')) {
                    Auditoria::registrar('ambiente_fiscal_alterado', null, null, ['de' => $antes, 'para' => (int) App::opcao('fiscal_ambiente')], $u->id);
                }
                Auditoria::registrar('configuracoes_alteradas', null, null, null, $u->id);
                Http::aviso('Configurações salvas.');
            } elseif ($acao === 'segredo' && isset(self::SEGREDOS[Http::p('nome')])) {
                $v = (string) ($_POST['valor'] ?? '');
                $v === '' ? Cofre::remover((string) Http::p('nome'), $u->id) : Cofre::guardar((string) Http::p('nome'), $v, $u->id);
                Http::aviso('Credencial guardada no cofre.');
            } elseif ($acao === 'categoria' && Http::p('nome')) {
                $db->prepare('INSERT IGNORE INTO categorias (nome, tipo, palavras_chave) VALUES (?, ?, ?)')
                    ->execute([Http::p('nome'), Http::p('tipo') === 'receita' ? 'receita' : 'despesa', Http::p('palavras_chave') ?: null]);
                Http::aviso('Categoria criada.');
            } elseif ($acao === 'regra' && Http::p('valor')) {
                $tipo = Http::p('tipo') === 'cnpj' ? 'cnpj' : 'palavra';
                $valor = $tipo === 'cnpj' ? preg_replace('/\D/', '', (string) Http::p('valor')) : mb_strtolower((string) Http::p('valor'));
                $db->prepare("INSERT INTO regras_classificacao (tipo, valor, categoria_id, origem) VALUES (?, ?, ?, 'manual')
                              ON DUPLICATE KEY UPDATE categoria_id = VALUES(categoria_id), origem = 'manual'")->execute([$tipo, $valor, (int) Http::p('categoria_id')]);
                Http::aviso('Regra salva.');
            }
            Http::ir('?p=config');
        }
        $cats = array_column($db->query('SELECT id, nome FROM categorias ORDER BY nome')->fetchAll(), 'nome', 'id');
        $o = static fn ($k, $p = '') => V::e(App::opcao($k, $p));
        $h = '<form method="post" class="card form">' . Http::csrf() . '<input type="hidden" name="acao" value="opcoes"><h2>Configurações</h2><div class="grade2">'
            . '<label>Provedor do WhatsApp' . V::select('whatsapp_provedor', ['waha' => 'WAHA (na VPS)', 'meta' => 'Meta Cloud API'], App::opcao('whatsapp_provedor', 'waha')) . '</label>'
            . '<label>Endereço interno do WAHA<input name="waha_url" value="' . $o('waha_url', 'http://waha:3000') . '"></label>'
            . '<label>Sessão do WAHA<input name="waha_sessao" value="' . $o('waha_sessao', 'default') . '"></label>'
            . '<label>Meta: Phone number ID<input name="meta_phone_number_id" value="' . $o('meta_phone_number_id') . '"></label>'
            . '<label>Ambiente fiscal' . V::select('fiscal_ambiente', ['2' => 'Homologação (teste)', '1' => 'Produção'], App::opcao('fiscal_ambiente', '2')) . '</label>'
            . '<label>Guardar documentos por (anos)<input type="number" name="retencao_anos" min="5" max="20" value="' . $o('retencao_anos', '5') . '"></label>'
            . '<label>Modelo de IA<input name="ia_modelo" value="' . $o('ia_modelo', 'claude-opus-5-5') . '"></label></div>'
            . '<label class="check"><input type="checkbox" name="whatsapp_confirmar" value="1"' . (App::opcao('whatsapp_confirmar', '1') === '1' ? ' checked' : '') . '> Responder no WhatsApp confirmando cada lançamento</label>'
            . '<label class="check"><input type="checkbox" name="nfse_ativa" value="1"' . (App::opcao('nfse_ativa', '1') === '1' ? ' checked' : '') . '> Buscar NFS-e no Ambiente de Dados Nacional</label>'
            . '<button>Salvar</button></form>';

        $h .= '<div class="card"><h3>Credenciais (cofre criptografado)</h3><p class="mini">Os valores nunca são exibidos depois de salvos. Deixe em branco e salve para remover.</p>';
        foreach (self::SEGREDOS as $nome => $rotulo) {
            $h .= '<form method="post" class="linha-form">' . Http::csrf() . '<input type="hidden" name="acao" value="segredo"><input type="hidden" name="nome" value="' . $nome . '">'
                . '<label>' . V::e($rotulo) . ' ' . (Cofre::existe($nome) ? '<span class="tag">configurada</span>' : '<span class="tag aberto">pendente</span>') . '</label>'
                . '<input type="password" name="valor" autocomplete="off" placeholder="nova credencial"><button class="secundario">Salvar</button></form>';
        }
        $h .= '</div><div class="grade2"><form method="post" class="card form">' . Http::csrf() . '<input type="hidden" name="acao" value="categoria"><h3>Nova categoria</h3>'
            . '<label>Nome<input name="nome" required maxlength="60"></label><label>Tipo' . V::select('tipo', ['despesa' => 'Despesa', 'receita' => 'Receita'], 'despesa') . '</label>'
            . '<label>Palavras-chave (vírgula)<input name="palavras_chave"></label><button>Criar</button></form>'
            . '<form method="post" class="card form">' . Http::csrf() . '<input type="hidden" name="acao" value="regra"><h3>Regra de classificação</h3>'
            . '<label>Quando' . V::select('tipo', ['palavra' => 'o texto contém', 'cnpj' => 'o CNPJ do emitente for'], 'palavra') . '</label>'
            . '<label>Valor<input name="valor" required></label><label>Categoria' . V::select('categoria_id', $cats, null) . '</label><button>Salvar regra</button></form></div>';

        $regras = $db->query('SELECT r.*, c.nome FROM regras_classificacao r JOIN categorias c ON c.id = r.categoria_id ORDER BY r.usos DESC LIMIT 100')->fetchAll();
        if ($regras) {
            $h .= '<div class="card"><h3>Regras (manuais e aprendidas)</h3><div class="rolagem"><table><tr><th>Tipo</th><th>Valor</th><th>Categoria</th><th>Origem</th><th class="num">Usos</th></tr>';
            foreach ($regras as $r) {
                $h .= '<tr><td>' . $r['tipo'] . '</td><td>' . V::e($r['valor']) . '</td><td>' . V::e($r['nome']) . '</td><td>' . $r['origem'] . '</td><td class="num">' . (int) $r['usos'] . '</td></tr>';
            }
            $h .= '</table></div></div>';
        }
        $h .= '<p><a class="btn secundario" href="?p=auditoria">Ver auditoria</a> <a class="btn secundario" href="?p=usuarios">Usuários e acessos</a></p>';
        V::pagina('Configurações', $h);
    }

    public static function auditoria(): void
    {
        self::exigirAdmin();
        $v = Auditoria::verificar();
        $h = '<div class="aviso ' . ($v['ok'] ? 'ok' : 'erro') . '">' . ($v['ok']
            ? 'Trilha de auditoria íntegra: ' . $v['registros'] . ' registros conferidos.'
            : 'ATENÇÃO: a trilha foi alterada fora do sistema a partir do registro #' . $v['quebra_em'] . '.') . '</div>';
        $h .= '<div class="card"><h2>Auditoria</h2><div class="rolagem"><table><tr><th>Quando</th><th>Quem</th><th>Ação</th><th>Registro</th><th>Detalhes</th><th>IP</th></tr>';
        $st = App::db()->query('SELECT a.*, u.nome FROM auditoria a LEFT JOIN usuarios u ON u.id = a.usuario_id ORDER BY a.id DESC LIMIT 300');
        foreach ($st->fetchAll() as $a) {
            $h .= '<tr><td class="mini">' . date('d/m/Y H:i:s', strtotime($a['criado_em'])) . '</td><td>' . V::e($a['nome'] ?? $a['ator']) . '</td><td>' . V::e($a['acao']) . '</td>'
                . '<td class="mini">' . V::e($a['entidade']) . ($a['entidade_id'] ? ' #' . (int) $a['entidade_id'] : '') . '</td>'
                . '<td class="mini detalhes">' . V::e($a['dados']) . '</td><td class="mini">' . V::e($a['ip']) . '</td></tr>';
        }
        V::pagina('Auditoria', $h . '</table></div></div>');
    }
}
