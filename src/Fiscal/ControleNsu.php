<?php

declare(strict_types=1);

namespace Erp\Fiscal;

use Erp\Core\App;

/** Controle independente do último NSU por morador (CPF), serviço e ambiente, com bloqueios e retentativas. */
final class ControleNsu
{
    public static function obter(int $moradorId, string $servico, int $ambiente): array
    {
        $db = App::db();
        $db->prepare('INSERT IGNORE INTO nsu_controle (morador_id, servico, ambiente) VALUES (?, ?, ?)')->execute([$moradorId, $servico, $ambiente]);
        $st = $db->prepare('SELECT * FROM nsu_controle WHERE morador_id = ? AND servico = ? AND ambiente = ?');
        $st->execute([$moradorId, $servico, $ambiente]);
        return $st->fetch();
    }

    public static function bloqueado(array $c): bool
    {
        return $c['bloqueado_ate'] !== null && strtotime($c['bloqueado_ate']) > time();
    }

    public static function sucesso(int $moradorId, string $servico, int $ambiente, int $ultNsu, int $maxNsu, ?int $esperarSegundos, string $status): void
    {
        App::db()->prepare('UPDATE nsu_controle SET ult_nsu = ?, max_nsu = ?, bloqueado_ate = ?, falhas_seguidas = 0, ultima_execucao = NOW(), ultimo_status = ?
                            WHERE morador_id = ? AND servico = ? AND ambiente = ?')
            ->execute([$ultNsu, $maxNsu, $esperarSegundos ? date('Y-m-d H:i:s', time() + $esperarSegundos) : null, mb_substr($status, 0, 255), $moradorId, $servico, $ambiente]);
    }

    /** Guarda até onde já foi processado (sem mexer no contador de falhas). */
    public static function salvarPosicao(int $moradorId, string $servico, int $ambiente, int $ultNsu, int $maxNsu): void
    {
        App::db()->prepare('UPDATE nsu_controle SET ult_nsu = ?, max_nsu = ? WHERE morador_id = ? AND servico = ? AND ambiente = ?')
            ->execute([$ultNsu, $maxNsu, $moradorId, $servico, $ambiente]);
    }

    /** Falha: espera 5 min, 10, 20... até 6 horas antes de tentar de novo. */
    public static function falha(int $moradorId, string $servico, int $ambiente, string $erro): void
    {
        $c = self::obter($moradorId, $servico, $ambiente);
        $falhas = (int) $c['falhas_seguidas'] + 1;
        $espera = min(6 * 3600, 300 * (2 ** ($falhas - 1)));
        App::db()->prepare('UPDATE nsu_controle SET falhas_seguidas = ?, bloqueado_ate = ?, ultima_execucao = NOW(), ultimo_status = ?
                            WHERE morador_id = ? AND servico = ? AND ambiente = ?')
            ->execute([$falhas, date('Y-m-d H:i:s', time() + $espera), mb_substr('Erro: ' . $erro, 0, 255), $moradorId, $servico, $ambiente]);
    }
}
