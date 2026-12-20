<?php

declare(strict_types=1);

namespace Erp\Web;

use Erp\Auth\Usuario;
use Erp\Core\App;

/** Sessão, CSRF, redirecionamentos e utilidades de requisição. */
final class Http
{
    private const INATIVIDADE = 1800; // 30 minutos

    public static function iniciarSessao(): void
    {
        $https = (($_SERVER['HTTPS'] ?? '') === 'on') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('erp_sessao');
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https, 'path' => '/']);
        session_start();
        if (isset($_SESSION['ultimo_uso']) && time() - $_SESSION['ultimo_uso'] > self::INATIVIDADE) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['ultimo_uso'] = time();

        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'");
        if ($https) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    public static function usuario(): ?Usuario
    {
        static $u = false;
        if ($u === false) {
            $u = isset($_SESSION['usuario_id']) && !empty($_SESSION['mfa_ok']) ? Usuario::carregar((int) $_SESSION['usuario_id']) : null;
        }
        return $u;
    }

    public static function csrf(): string
    {
        $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
        return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
    }

    public static function exigirPost(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
            http_response_code(400);
            exit('Requisição inválida. Volte e tente de novo.');
        }
    }

    public static function post(): bool
    {
        return $_SERVER['REQUEST_METHOD'] === 'POST';
    }

    public static function ir(string $url): never
    {
        header('Location: ' . $url);
        exit;
    }

    public static function aviso(string $texto, string $tipo = 'ok'): void
    {
        $_SESSION['aviso'] = [$tipo, $texto];
    }

    public static function pegarAviso(): ?array
    {
        $a = $_SESSION['aviso'] ?? null;
        unset($_SESSION['aviso']);
        return $a;
    }

    public static function negar(): never
    {
        http_response_code(403);
        Visao::pagina('Sem permissão', '<div class="card"><h2>Sem permissão</h2><p>Você não tem autorização para ver esta página ou estes dados.</p></div>');
        exit;
    }

    public static function g(string $k, ?string $padrao = null): ?string
    {
        $v = $_GET[$k] ?? $padrao;
        return is_string($v) ? $v : $padrao;
    }

    public static function p(string $k, ?string $padrao = null): ?string
    {
        $v = $_POST[$k] ?? $padrao;
        return is_string($v) ? trim($v) : $padrao;
    }

    public static function mes(?string $m): string
    {
        return preg_match('/^\d{4}-\d{2}$/', (string) $m) ? (string) $m : date('Y-m');
    }

    public static function ip(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? '';
    }

    public static function app(): string
    {
        return App::env('ERP_NOME', 'ERP Residencial · Família Ribeiro');
    }
}
