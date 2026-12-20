<?php

declare(strict_types=1);

namespace Erp\Core;

/**
 * Trilha de auditoria somente-inclusão. Cada registro guarda o hash do anterior,
 * então qualquer alteração manual no banco quebra a cadeia e aparece em verificar().
 */
final class Auditoria
{
    private static ?int $usuarioAtual = null;
    private static string $atorAtual = 'sistema';

    public static function definirAtor(string $ator, ?int $usuarioId = null): void
    {
        self::$atorAtual = $ator;
        self::$usuarioAtual = $usuarioId;
    }

    public static function registrar(string $acao, ?string $entidade = null, ?int $entidadeId = null, ?array $dados = null, ?int $usuarioId = null): void
    {
        $db = App::db();
        $usuarioId ??= self::$usuarioAtual;
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $json = $dados === null ? null : json_encode(self::semSegredos($dados), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $agora = (new \DateTimeImmutable())->format('Y-m-d H:i:s.v');

        $db->beginTransaction();
        try {
            $anterior = $db->query('SELECT hash FROM auditoria ORDER BY id DESC LIMIT 1 FOR UPDATE')->fetchColumn() ?: null;
            $hash = hash('sha256', implode('|', [$anterior, $usuarioId, self::$atorAtual, $acao, $entidade, $entidadeId, $json, $agora]));
            $db->prepare('INSERT INTO auditoria (usuario_id, ator, acao, entidade, entidade_id, dados, ip, hash_anterior, hash, criado_em)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$usuarioId, self::$atorAtual, $acao, $entidade, $entidadeId, $json, $ip, $anterior, $hash, $agora]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** @return array{ok:bool,registros:int,quebra_em:?int} */
    public static function verificar(): array
    {
        $anterior = null;
        $n = 0;
        $st = App::db()->query('SELECT * FROM auditoria ORDER BY id');
        while ($r = $st->fetch()) {
            $n++;
            $dados = $r['dados'];
            $data = substr($r['criado_em'], 0, 23);
            $esperado = hash('sha256', implode('|', [$anterior, $r['usuario_id'], $r['ator'], $r['acao'], $r['entidade'], $r['entidade_id'], $dados, $data]));
            if ($r['hash_anterior'] !== $anterior || !hash_equals($esperado, $r['hash'])) {
                return ['ok' => false, 'registros' => $n, 'quebra_em' => (int) $r['id']];
            }
            $anterior = $r['hash'];
        }
        return ['ok' => true, 'registros' => $n, 'quebra_em' => null];
    }

    private static function semSegredos(array $dados): array
    {
        foreach ($dados as $k => $v) {
            if (is_array($v)) {
                $dados[$k] = self::semSegredos($v);
            } elseif (preg_match('/senha|token|segredo|secret|chave_api|api_key|pfx/i', (string) $k)) {
                $dados[$k] = '***';
            }
        }
        return $dados;
    }
}
