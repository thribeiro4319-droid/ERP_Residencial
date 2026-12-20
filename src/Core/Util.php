<?php

declare(strict_types=1);

namespace Erp\Core;

final class Util
{
    public static function soDigitos(?string $s): string
    {
        return preg_replace('/\D+/', '', (string) $s) ?? '';
    }

    /** "1.234,56" ou "1234.56" -> 1234.56 */
    public static function numero(?string $s): ?float
    {
        $s = trim((string) $s);
        if ($s === '') {
            return null;
        }
        // Pega o último número do texto ("Qtde.: 3" -> "3", "R$ 1.234,56" -> "1.234,56")
        if (!preg_match_all('/-?\d[\d.,]*/', $s, $m)) {
            return null;
        }
        $s = rtrim((string) end($m[0]), '.,');
        if (str_contains($s, ',')) {
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        }
        return is_numeric($s) ? (float) $s : null;
    }

    /** Aceita "2026-12-20T10:00:00-03:00", "20/12/2026 10:00" etc. */
    public static function data(?string $s): ?string
    {
        $s = trim((string) $s);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        if (preg_match('/(\d{2})\/(\d{2})\/(\d{4})/', $s, $m)) {
            return "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        return null;
    }

    /** Procura uma chave de acesso de 44 dígitos (com ou sem espaços) no texto. */
    public static function acharChave(string $texto): ?string
    {
        if (preg_match('/(?:p=|chNFe=)(\d{44})/', $texto, $m)) {
            return $m[1];
        }
        if (preg_match('/(?<!\d)((?:\d[\s.]?){43}\d)(?!\d)/', $texto, $m)) {
            $chave = self::soDigitos($m[1]);
            return self::chaveValida($chave) ? $chave : null;
        }
        return null;
    }

    /** Valida o dígito verificador (módulo 11) da chave de acesso de NF-e/NFC-e (44 dígitos). */
    public static function chaveValida(string $chave): bool
    {
        if (!preg_match('/^\d{44}$/', $chave)) {
            return false;
        }
        $soma = 0;
        $peso = 2;
        for ($i = 42; $i >= 0; $i--) {
            $soma += (int) $chave[$i] * $peso;
            $peso = $peso === 9 ? 2 : $peso + 1;
        }
        $resto = $soma % 11;
        $dv = ($resto < 2) ? 0 : 11 - $resto;
        return $dv === (int) $chave[43];
    }

    public static function moeda(float $v): string
    {
        return 'R$ ' . number_format($v, 2, ',', '.');
    }

    public static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
