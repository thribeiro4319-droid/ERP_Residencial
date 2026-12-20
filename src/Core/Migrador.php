<?php

declare(strict_types=1);

namespace Erp\Core;

use PDO;

/** Aplica, em ordem, os arquivos database/migrations/NNN_*.sql ainda não aplicados. */
final class Migrador
{
    /** @return list<string> migrations aplicadas agora */
    public static function migrar(PDO $db, ?string $pasta = null): array
    {
        $pasta ??= App::raiz() . '/database/migrations';
        $db->exec('CREATE TABLE IF NOT EXISTS migrations (nome VARCHAR(120) PRIMARY KEY, aplicada_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $feitas = $db->query('SELECT nome FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
        $arquivos = glob("$pasta/*.sql") ?: [];
        sort($arquivos);
        $aplicadas = [];
        foreach ($arquivos as $arq) {
            $nome = basename($arq);
            if (in_array($nome, $feitas, true)) {
                continue;
            }
            foreach (self::comandos((string) file_get_contents($arq)) as $sql) {
                $db->exec($sql);
            }
            $db->prepare('INSERT INTO migrations (nome) VALUES (?)')->execute([$nome]);
            $aplicadas[] = $nome;
        }
        return $aplicadas;
    }

    /** @return list<string> */
    private static function comandos(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
        return array_values(array_filter(array_map('trim', preg_split('/;\s*(\r?\n|$)/', $sql) ?: [])));
    }
}
