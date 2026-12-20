<?php

declare(strict_types=1);

namespace Erp\Auth;

/** TOTP (RFC 6238) compatível com Google Authenticator, Microsoft Authenticator, Authy etc. */
final class Totp
{
    private const ALFABETO = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function gerarSegredo(): string
    {
        return self::base32(random_bytes(20));
    }

    public static function uri(string $segredo, string $conta, string $emissor = 'ERP Residencial'): string
    {
        return 'otpauth://totp/' . rawurlencode("$emissor:$conta") . '?secret=' . $segredo
            . '&issuer=' . rawurlencode($emissor) . '&algorithm=SHA1&digits=6&period=30';
    }

    public static function codigo(string $segredo, int $passo): string
    {
        $chave = self::deBase32($segredo);
        $hmac = hash_hmac('sha1', pack('J', $passo), $chave, true);
        $off = ord($hmac[19]) & 0x0f;
        $num = ((ord($hmac[$off]) & 0x7f) << 24) | (ord($hmac[$off + 1]) << 16) | (ord($hmac[$off + 2]) << 8) | ord($hmac[$off + 3]);
        return str_pad((string) ($num % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Confere o código aceitando 1 passo de diferença de relógio.
     * @return int|null o passo usado (para impedir reutilização) ou null se inválido
     */
    public static function verificar(string $segredo, string $codigo, ?int $agora = null, ?int $ultimoPassoUsado = null): ?int
    {
        $codigo = preg_replace('/\D/', '', $codigo) ?? '';
        if (strlen($codigo) !== 6) {
            return null;
        }
        $passo = intdiv($agora ?? time(), 30);
        foreach ([0, -1, 1] as $d) {
            $p = $passo + $d;
            if ($ultimoPassoUsado !== null && $p <= $ultimoPassoUsado) {
                continue;
            }
            if (hash_equals(self::codigo($segredo, $p), $codigo)) {
                return $p;
            }
        }
        return null;
    }

    private static function base32(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $grupo) {
            $out .= self::ALFABETO[bindec(str_pad($grupo, 5, '0'))];
        }
        return $out;
    }

    private static function deBase32(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32) ?? '');
        $bits = '';
        foreach (str_split($b32) as $c) {
            $bits .= str_pad(decbin((int) strpos(self::ALFABETO, $c)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}
