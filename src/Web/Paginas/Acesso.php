<?php

declare(strict_types=1);

namespace Erp\Web\Paginas;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Erp\Auth\Autenticacao;
use Erp\Auth\Totp;
use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Core\Cofre;
use Erp\Web\Http;
use Erp\Web\Visao as V;

/** Login em duas etapas (senha + código do aplicativo), cadastro do MFA, perfil e saída. */
final class Acesso
{
    public static function login(): void
    {
        $erro = '';
        if (Http::post()) {
            Http::exigirPost();
            $r = Autenticacao::verificarSenha((string) Http::p('email'), (string) ($_POST['senha'] ?? ''));
            if ($r['ok']) {
                session_regenerate_id(true);
                $_SESSION = ['usuario_id' => $r['usuario_id'], 'mfa_ok' => false, 'ultimo_uso' => time(), 'csrf' => bin2hex(random_bytes(16))];
                Http::ir($r['configurar_mfa'] ? '?p=mfa-configurar' : '?p=mfa');
            }
            usleep(400000);
            $erro = $r['erro'];
        }
        V::pagina('Entrar', '<form method="post" class="card login"><img src="assets/logo.jpg" alt="ERP Residencial Família Ribeiro">'
            . ($erro ? '<p class="erro">' . V::e($erro) . '</p>' : '') . Http::csrf()
            . '<label>E-mail<input type="email" name="email" autocomplete="username" required autofocus></label>'
            . '<label>Senha<input type="password" name="senha" autocomplete="current-password" required></label>'
            . '<button>Entrar</button></form>', false);
    }

    public static function mfa(): void
    {
        $uid = (int) ($_SESSION['usuario_id'] ?? 0);
        if (!$uid) {
            Http::ir('?p=login');
        }
        $erro = '';
        if (Http::post()) {
            Http::exigirPost();
            if (Autenticacao::verificarMfa($uid, (string) Http::p('codigo'))) {
                session_regenerate_id(true);
                $_SESSION['mfa_ok'] = true;
                Http::ir('?p=painel');
            }
            $erro = 'Código inválido ou já usado. Confira o horário do celular e tente o próximo código.';
        }
        V::pagina('Verificação', '<form method="post" class="card login"><img src="assets/logo.jpg" alt="">'
            . '<h2>Verificação em duas etapas</h2><p class="mini">Digite o código de 6 dígitos do seu aplicativo autenticador.</p>'
            . ($erro ? '<p class="erro">' . $erro . '</p>' : '') . Http::csrf()
            . '<input name="codigo" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus>'
            . '<button>Confirmar</button><p class="mini"><a href="?p=sair">Voltar</a></p></form>', false);
    }

    public static function configurarMfa(): void
    {
        $uid = (int) ($_SESSION['usuario_id'] ?? 0);
        if (!$uid) {
            Http::ir('?p=login');
        }
        $st = App::db()->prepare('SELECT email, mfa_ativo, mfa_segredo_cripto FROM usuarios WHERE id = ?');
        $st->execute([$uid]);
        $u = $st->fetch();
        // Quem já tem MFA ativo só troca o aparelho estando logado (perfil)
        if ($u['mfa_ativo'] && empty($_SESSION['mfa_ok'])) {
            Http::ir('?p=mfa');
        }
        $erro = '';
        if (Http::post()) {
            Http::exigirPost();
            if (Autenticacao::ativarMfa($uid, (string) Http::p('codigo'))) {
                $_SESSION['mfa_ok'] = true;
                Http::aviso('Verificação em duas etapas ativada.');
                Http::ir('?p=painel');
            }
            $erro = 'Código não confere. Escaneie de novo e digite o código atual.';
            $segredo = Cofre::decifrar($u['mfa_segredo_cripto'], "mfa:$uid");
        } else {
            $segredo = Autenticacao::prepararMfa($uid);
        }
        $uri = Totp::uri($segredo, $u['email'], 'ERP Residencial');
        $svg = (new QRCode(new QROptions(['outputType' => 'svg', 'outputBase64' => true, 'svgUseFillAttributes' => true])))->render($uri);
        V::pagina('Ativar verificação', '<form method="post" class="card login"><h2>Proteja sua conta</h2>'
            . '<p class="mini">1. Instale um aplicativo autenticador (Google Authenticator, Microsoft Authenticator ou Authy).<br>'
            . '2. Escaneie o código abaixo.<br>3. Digite o código de 6 dígitos que aparecer.</p>'
            . '<img class="qr" src="' . V::e($svg) . '" alt="QR Code do autenticador">'
            . '<p class="mini">Sem câmera? Digite a chave: <code>' . V::e(chunk_split($segredo, 4, ' ')) . '</code></p>'
            . ($erro ? '<p class="erro">' . $erro . '</p>' : '') . Http::csrf()
            . '<input name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus><button>Ativar</button></form>', false);
    }

    public static function sair(): void
    {
        if (isset($_SESSION['usuario_id'])) {
            Auditoria::registrar('logout', 'usuarios', (int) $_SESSION['usuario_id'], null, (int) $_SESSION['usuario_id']);
        }
        $_SESSION = [];
        session_destroy();
        Http::ir('?p=login');
    }

    public static function perfil(): void
    {
        $u = Http::usuario();
        if (Http::post()) {
            Http::exigirPost();
            $st = App::db()->prepare('SELECT senha_hash FROM usuarios WHERE id = ?');
            $st->execute([$u->id]);
            if (!password_verify((string) ($_POST['atual'] ?? ''), (string) $st->fetchColumn())) {
                Http::aviso('Senha atual incorreta.', 'erro');
            } elseif (($_POST['nova'] ?? '') !== ($_POST['confirma'] ?? '')) {
                Http::aviso('A confirmação não confere.', 'erro');
            } else {
                try {
                    Autenticacao::trocarSenha($u->id, (string) $_POST['nova']);
                    Http::aviso('Senha alterada.');
                } catch (\InvalidArgumentException $e) {
                    Http::aviso($e->getMessage(), 'erro');
                }
            }
            Http::ir('?p=perfil');
        }
        V::pagina('Meu perfil', '<div class="grade2"><form method="post" class="card form">' . Http::csrf()
            . '<h2>Trocar senha</h2><label>Senha atual<input type="password" name="atual" required autocomplete="current-password"></label>'
            . '<label>Nova senha (mín. 10 caracteres, com letras e números)<input type="password" name="nova" required minlength="10" autocomplete="new-password"></label>'
            . '<label>Confirmar nova senha<input type="password" name="confirma" required autocomplete="new-password"></label><button>Salvar</button></form>'
            . '<div class="card"><h2>Verificação em duas etapas</h2><p>Ativa. Trocou de celular?</p>'
            . '<a class="btn secundario" href="?p=mfa-configurar">Configurar em outro aparelho</a>'
            . '<p class="mini">Ao configurar de novo, o aparelho antigo deixa de funcionar.</p></div></div>');
    }
}
