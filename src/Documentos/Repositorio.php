<?php

declare(strict_types=1);

namespace Erp\Documentos;

use Erp\Core\App;
use Erp\Core\Auditoria;

/**
 * Guarda o arquivo ORIGINAL de cada documento (XML, PDF, imagem), identificado pelo SHA-256.
 * O mesmo arquivo enviado duas vezes é reconhecido e não gera novo registro.
 */
final class Repositorio
{
    /**
     * @return array{id:int,novo:bool}
     */
    public static function guardar(string $conteudo, string $origem, string $tipo, ?string $mime, ?string $nomeOriginal, ?int $moradorId, ?string $chave = null): array
    {
        $db = App::db();
        $sha = hash('sha256', $conteudo);
        $st = $db->prepare('SELECT id FROM documentos WHERE sha256 = ?');
        $st->execute([$sha]);
        if ($id = $st->fetchColumn()) {
            if ($chave !== null) {
                $db->prepare('UPDATE documentos SET chave_acesso = COALESCE(chave_acesso, ?) WHERE id = ?')->execute([$chave, $id]);
            }
            return ['id' => (int) $id, 'novo' => false];
        }

        $ext = self::extensao($mime, $nomeOriginal);
        $rel = date('Y/m/') . $sha . ".$ext";
        $abs = App::storage('documentos/' . $rel);
        @mkdir(dirname($abs), 0750, true);
        if (file_put_contents($abs, $conteudo, LOCK_EX) === false) {
            throw new \RuntimeException('Não foi possível gravar o documento');
        }
        @chmod($abs, 0440); // original preservado: somente leitura

        $anos = max(1, (int) App::opcao('retencao_anos', '5'));
        $db->prepare('INSERT INTO documentos (morador_id, origem, tipo, mime, nome_original, sha256, chave_acesso, caminho, tamanho, reter_ate)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$moradorId, $origem, $tipo, $mime, $nomeOriginal ? mb_substr($nomeOriginal, 0, 255) : null, $sha, $chave, $rel,
                strlen($conteudo), date('Y-m-d', strtotime("+$anos years"))]);
        $id = (int) $db->lastInsertId();
        Auditoria::registrar('documento_recebido', 'documentos', $id, ['origem' => $origem, 'tipo' => $tipo, 'sha256' => $sha, 'chave' => $chave]);
        return ['id' => $id, 'novo' => true];
    }

    public static function caminhoAbsoluto(string $rel): ?string
    {
        $base = realpath(App::storage('documentos'));
        $abs = $base ? realpath($base . '/' . $rel) : false;
        return ($abs && str_starts_with($abs, $base . DIRECTORY_SEPARATOR)) ? $abs : null;
    }

    /**
     * Política de retenção (LGPD): apaga os arquivos cujo prazo de guarda venceu.
     * Os lançamentos continuam; só perdem o vínculo com o arquivo.
     * @return int quantidade apagada
     */
    public static function aplicarRetencao(): int
    {
        $db = App::db();
        $vencidos = $db->query('SELECT id, caminho FROM documentos WHERE reter_ate < CURDATE()')->fetchAll();
        foreach ($vencidos as $d) {
            if ($abs = self::caminhoAbsoluto($d['caminho'])) {
                @chmod($abs, 0640);
                @unlink($abs);
            }
            $db->prepare('UPDATE lancamentos SET documento_id = NULL WHERE documento_id = ?')->execute([$d['id']]);
            $db->prepare('DELETE FROM documentos WHERE id = ?')->execute([$d['id']]);
            Auditoria::registrar('documento_expurgado', 'documentos', (int) $d['id'], ['motivo' => 'retencao']);
        }
        return count($vencidos);
    }

    private static function extensao(?string $mime, ?string $nome): string
    {
        $n = strtolower((string) $nome);
        return match (true) {
            str_contains((string) $mime, 'xml') || str_ends_with($n, '.xml') => 'xml',
            $mime === 'application/pdf' || str_ends_with($n, '.pdf') => 'pdf',
            $mime === 'image/png' => 'png',
            $mime === 'image/webp' => 'webp',
            str_starts_with((string) $mime, 'image/') => 'jpg',
            str_starts_with((string) $mime, 'text/') => 'txt',
            default => 'bin',
        };
    }
}
