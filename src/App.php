<?php

declare(strict_types=1);

namespace Erp;

use PDO;

/** Configuração, banco e log compartilhados. */
final class App
{
    private static ?array $config = null;
    private static ?PDO $pdo = null;

    public static function raiz(): string
    {
        return dirname(__DIR__);
    }

    public static function config(?string $secao = null): array
    {
        if (self::$config === null) {
            $arquivo = self::raiz() . '/config/config.php';
            if (!is_file($arquivo)) {
                throw new \RuntimeException('Crie config/config.php a partir de config/config.example.php');
            }
            self::$config = require $arquivo;
            date_default_timezone_set(self::$config['app']['fuso'] ?? 'America/Sao_Paulo');
        }
        return $secao === null ? self::$config : (self::$config[$secao] ?? []);
    }

    public static function db(): PDO
    {
        if (self::$pdo === null) {
            $c = self::config('db');
            self::$pdo = new PDO($c['dsn'], $c['usuario'] ?? null, $c['senha'] ?? null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }
        return self::$pdo;
    }

    public static function log(string $canal, string $mensagem): void
    {
        $linha = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $mensagem);
        @file_put_contents(self::raiz() . "/storage/logs/{$canal}.log", $linha, FILE_APPEND | LOCK_EX);
    }
}
