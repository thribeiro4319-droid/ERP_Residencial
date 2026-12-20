<?php

declare(strict_types=1);

namespace Erp\Auth;

use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Core\Cofre;

/** Login com senha + segundo fator (TOTP), bloqueio por tentativas e gestão de usuários. */
final class Autenticacao
{
    public const MAX_FALHAS = 5;
    public const MINUTOS_BLOQUEIO = 15;

    /**
     * 1º passo: e-mail e senha.
     * @return array{ok:bool,usuario_id?:int,precisa_mfa?:bool,configurar_mfa?:bool,erro?:string}
     */
    public static function verificarSenha(string $email, string $senha): array
    {
        $db = App::db();
        $st = $db->prepare('SELECT * FROM usuarios WHERE email = ? AND ativo = 1');
        $st->execute([mb_strtolower(trim($email))]);
        $u = $st->fetch();

        if (!$u) {
            password_verify($senha, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG'); // tempo constante
            Auditoria::registrar('login_falhou', 'usuarios', null, ['email' => $email]);
            return ['ok' => false, 'erro' => 'E-mail ou senha incorretos'];
        }
        if ($u['bloqueado_ate'] && strtotime($u['bloqueado_ate']) > time()) {
            return ['ok' => false, 'erro' => 'Acesso bloqueado temporariamente. Tente novamente mais tarde.'];
        }
        if (!password_verify($senha, $u['senha_hash'])) {
            $falhas = (int) $u['falhas_login'] + 1;
            $bloqueio = $falhas >= self::MAX_FALHAS ? date('Y-m-d H:i:s', time() + self::MINUTOS_BLOQUEIO * 60) : null;
            $db->prepare('UPDATE usuarios SET falhas_login = ?, bloqueado_ate = ? WHERE id = ?')
                ->execute([$bloqueio ? 0 : $falhas, $bloqueio, $u['id']]);
            Auditoria::registrar($bloqueio ? 'login_bloqueado' : 'login_falhou', 'usuarios', (int) $u['id'], null, (int) $u['id']);
            return ['ok' => false, 'erro' => 'E-mail ou senha incorretos'];
        }
        if (password_needs_rehash($u['senha_hash'], PASSWORD_DEFAULT)) {
            $db->prepare('UPDATE usuarios SET senha_hash = ? WHERE id = ?')->execute([password_hash($senha, PASSWORD_DEFAULT), $u['id']]);
        }
        return [
            'ok' => true,
            'usuario_id' => (int) $u['id'],
            'precisa_mfa' => (bool) $u['mfa_ativo'],
            'configurar_mfa' => !$u['mfa_ativo'],
        ];
    }

    /** 2º passo: código do aplicativo autenticador. */
    public static function verificarMfa(int $usuarioId, string $codigo, ?int $agora = null): bool
    {
        $db = App::db();
        $st = $db->prepare('SELECT mfa_segredo_cripto, mfa_ultimo_passo, falhas_login, bloqueado_ate FROM usuarios WHERE id = ?');
        $st->execute([$usuarioId]);
        $u = $st->fetch();
        if (!$u || !$u['mfa_segredo_cripto'] || ($u['bloqueado_ate'] && strtotime($u['bloqueado_ate']) > time())) {
            return false;
        }
        $segredo = Cofre::decifrar($u['mfa_segredo_cripto'], "mfa:$usuarioId");
        $passo = Totp::verificar($segredo, $codigo, $agora, $u['mfa_ultimo_passo'] !== null ? (int) $u['mfa_ultimo_passo'] : null);
        if ($passo === null) {
            $falhas = (int) $u['falhas_login'] + 1;
            $bloqueio = $falhas >= self::MAX_FALHAS ? date('Y-m-d H:i:s', time() + self::MINUTOS_BLOQUEIO * 60) : null;
            $db->prepare('UPDATE usuarios SET falhas_login = ?, bloqueado_ate = ? WHERE id = ?')->execute([$bloqueio ? 0 : $falhas, $bloqueio, $usuarioId]);
            Auditoria::registrar('mfa_falhou', 'usuarios', $usuarioId, null, $usuarioId);
            return false;
        }
        $db->prepare('UPDATE usuarios SET mfa_ultimo_passo = ?, falhas_login = 0, bloqueado_ate = NULL, ultimo_login = NOW() WHERE id = ?')
            ->execute([$passo, $usuarioId]);
        Auditoria::registrar('login', 'usuarios', $usuarioId, null, $usuarioId);
        return true;
    }

    /** Gera (ou regenera) o segredo MFA ainda não ativado. Retorna o segredo em texto para mostrar no QR. */
    public static function prepararMfa(int $usuarioId): string
    {
        $segredo = Totp::gerarSegredo();
        App::db()->prepare('UPDATE usuarios SET mfa_segredo_cripto = ?, mfa_ativo = 0, mfa_ultimo_passo = NULL WHERE id = ?')
            ->execute([Cofre::cifrar($segredo, "mfa:$usuarioId"), $usuarioId]);
        return $segredo;
    }

    public static function ativarMfa(int $usuarioId, string $codigo, ?int $agora = null): bool
    {
        if (!self::verificarMfa($usuarioId, $codigo, $agora)) {
            return false;
        }
        App::db()->prepare('UPDATE usuarios SET mfa_ativo = 1 WHERE id = ?')->execute([$usuarioId]);
        Auditoria::registrar('mfa_ativado', 'usuarios', $usuarioId, null, $usuarioId);
        return true;
    }

    public static function senhaForte(string $senha): ?string
    {
        if (mb_strlen($senha) < 10) {
            return 'A senha precisa ter pelo menos 10 caracteres.';
        }
        if (!preg_match('/\d/', $senha) || !preg_match('/[A-Za-z]/', $senha)) {
            return 'Use letras e números na senha.';
        }
        return null;
    }

    public static function criarUsuario(string $nome, string $email, string $senha, string $papel, ?int $moradorId, ?int $criadoPor = null): int
    {
        if ($erro = self::senhaForte($senha)) {
            throw new \InvalidArgumentException($erro);
        }
        if (!in_array($papel, ['admin', 'morador', 'leitura'], true)) {
            throw new \InvalidArgumentException('Papel inválido');
        }
        $db = App::db();
        $db->prepare('INSERT INTO usuarios (nome, email, senha_hash, papel, morador_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([trim($nome), mb_strtolower(trim($email)), password_hash($senha, PASSWORD_DEFAULT), $papel, $moradorId]);
        $id = (int) $db->lastInsertId();
        Auditoria::registrar('usuario_criado', 'usuarios', $id, ['email' => $email, 'papel' => $papel, 'morador_id' => $moradorId], $criadoPor);
        return $id;
    }

    public static function trocarSenha(int $usuarioId, string $nova, ?int $porUsuario = null): void
    {
        if ($erro = self::senhaForte($nova)) {
            throw new \InvalidArgumentException($erro);
        }
        App::db()->prepare('UPDATE usuarios SET senha_hash = ? WHERE id = ?')->execute([password_hash($nova, PASSWORD_DEFAULT), $usuarioId]);
        Auditoria::registrar('senha_alterada', 'usuarios', $usuarioId, null, $porUsuario ?? $usuarioId);
    }
}
