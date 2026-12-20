<?php

declare(strict_types=1);

namespace Erp\Core;

use PDO;

/**
 * Configuração (variáveis de ambiente), conexão com o banco e log.
 * Credenciais de integrações NÃO ficam aqui: ficam no Cofre, criptografadas.
 */
final class App
{
    private static ?PDO $pdo = null;
    /** @var array<string,string>|null */
    private static ?array $env = null;

    public static function raiz(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function env(string $nome, ?string $padrao = null): ?string
    {
        if (self::$env === null) {
            self::$env = [];
            $arquivo = self::raiz() . '/.env';
            if (is_file($arquivo)) {
                foreach (file($arquivo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linha) {
                    if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/', $linha, $m) && !str_starts_with(trim($linha), '#')) {
                        self::$env[$m[1]] = trim($m[2], "\"'");
                    }
                }
            }
        }
        $v = getenv($nome);
        if ($v !== false && $v !== '') {
            return $v;
        }
        return self::$env[$nome] ?? $padrao;
    }

    public static function iniciar(): void
    {
        date_default_timezone_set(self::env('ERP_FUSO', 'America/Sao_Paulo'));
    }

    public static function storage(string $sub = ''): string
    {
        $base = self::env('ERP_STORAGE', self::raiz() . '/storage');
        return rtrim($base, '/') . ($sub !== '' ? '/' . ltrim($sub, '/') : '');
    }

    public static function db(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = new PDO(
                (string) self::env('ERP_DB_DSN', 'mysql:host=db;dbname=erp;charset=utf8mb4'),
                self::env('ERP_DB_USUARIO', 'erp'),
                self::env('ERP_DB_SENHA', ''),
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );
            self::$pdo->exec("SET time_zone = '" . (new \DateTime())->format('P') . "'");
        }
        return self::$pdo;
    }

    /** Usado pelos testes para trocar a conexão. */
    public static function usarConexao(?PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function log(string $canal, string $mensagem): void
    {
        $dir = self::storage('logs');
        @mkdir($dir, 0750, true);
        $linha = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $mensagem);
        @file_put_contents("$dir/$canal.log", $linha, FILE_APPEND | LOCK_EX);
    }

    /** Configurações de negócio guardadas no banco (não sensíveis). */
    public static function opcao(string $nome, ?string $padrao = null): ?string
    {
        $st = self::db()->prepare('SELECT valor FROM configuracoes WHERE nome = ?');
        $st->execute([$nome]);
        $v = $st->fetchColumn();
        return $v === false ? $padrao : $v;
    }

    public static function definirOpcao(string $nome, ?string $valor): void
    {
        self::db()->prepare('INSERT INTO configuracoes (nome, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')
            ->execute([$nome, $valor]);
    }
}
