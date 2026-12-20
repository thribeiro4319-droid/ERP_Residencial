<?php

declare(strict_types=1);

namespace Erp\Core;

/**
 * Cofre de segredos: criptografia autenticada (XChaCha20-Poly1305 via libsodium).
 * A chave mestra NUNCA fica no banco: vem da variável ERP_CHAVE_MESTRA ou de um
 * arquivo apontado por ERP_CHAVE_MESTRA_ARQUIVO (ex.: Docker secret).
 */
final class Cofre
{
    private const PREFIXO = 'v1:';
    private static ?string $chave = null;

    public static function gerarChave(): string
    {
        return base64_encode(random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES));
    }

    public static function definirChave(?string $base64): void
    {
        self::$chave = $base64 === null ? null : self::decodificar($base64);
    }

    private static function chave(): string
    {
        if (self::$chave === null) {
            $b64 = App::env('ERP_CHAVE_MESTRA');
            $arq = App::env('ERP_CHAVE_MESTRA_ARQUIVO');
            if (($b64 === null || $b64 === '') && $arq) {
                if (!is_readable($arq)) {
                    throw new \RuntimeException("Sem permissão para ler a chave mestra em $arq.");
                }
                $b64 = trim((string) file_get_contents($arq));
            }
            if (!$b64) {
                throw new \RuntimeException('Chave mestra não configurada (ERP_CHAVE_MESTRA ou ERP_CHAVE_MESTRA_ARQUIVO).');
            }
            self::$chave = self::decodificar($b64);
        }
        return self::$chave;
    }

    private static function decodificar(string $b64): string
    {
        $k = base64_decode($b64, true);
        if ($k === false || strlen($k) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new \RuntimeException('Chave mestra inválida: precisa ter 32 bytes em base64.');
        }
        return $k;
    }

    /** @param string $contexto amarra o texto cifrado ao seu uso (ex.: "cert:3:senha") */
    public static function cifrar(string $texto, string $contexto = ''): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $c = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($texto, $contexto, $nonce, self::chave());
        return self::PREFIXO . base64_encode($nonce . $c);
    }

    public static function decifrar(string $cifrado, string $contexto = ''): string
    {
        if (!str_starts_with($cifrado, self::PREFIXO)) {
            throw new \RuntimeException('Formato de segredo desconhecido');
        }
        $bruto = base64_decode(substr($cifrado, strlen(self::PREFIXO)), true);
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($bruto === false || strlen($bruto) <= $n) {
            throw new \RuntimeException('Segredo corrompido');
        }
        $texto = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bruto, $n), $contexto, substr($bruto, 0, $n), self::chave());
        if ($texto === false) {
            throw new \RuntimeException('Não foi possível decifrar: chave mestra errada ou dado alterado');
        }
        return $texto;
    }

    // ---- Segredos nomeados guardados na tabela "cofre" ----

    public static function guardar(string $nome, string $valor, ?int $usuarioId = null): void
    {
        App::db()->prepare('INSERT INTO cofre (nome, valor_cripto, atualizado_por) VALUES (?, ?, ?)
                            ON DUPLICATE KEY UPDATE valor_cripto = VALUES(valor_cripto), atualizado_por = VALUES(atualizado_por)')
            ->execute([$nome, self::cifrar($valor, "cofre:$nome"), $usuarioId]);
        Auditoria::registrar('segredo_alterado', 'cofre', null, ['nome' => $nome], $usuarioId);
    }

    public static function ler(string $nome): ?string
    {
        $st = App::db()->prepare('SELECT valor_cripto FROM cofre WHERE nome = ?');
        $st->execute([$nome]);
        $v = $st->fetchColumn();
        return $v === false ? null : self::decifrar((string) $v, "cofre:$nome");
    }

    public static function existe(string $nome): bool
    {
        $st = App::db()->prepare('SELECT 1 FROM cofre WHERE nome = ?');
        $st->execute([$nome]);
        return (bool) $st->fetchColumn();
    }

    public static function remover(string $nome, ?int $usuarioId = null): void
    {
        App::db()->prepare('DELETE FROM cofre WHERE nome = ?')->execute([$nome]);
        Auditoria::registrar('segredo_removido', 'cofre', null, ['nome' => $nome], $usuarioId);
    }
}
