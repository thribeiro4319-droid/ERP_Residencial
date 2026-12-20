<?php

declare(strict_types=1);

namespace Erp\Testes\Unit;

use Erp\Auth\Totp;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    public function testVetorOficialRfc6238(): void
    {
        // Segredo "12345678901234567890" em base32; T = 59s -> 94287082 (8 dígitos) -> 287082 em 6 dígitos
        $segredo = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame('287082', Totp::codigo($segredo, intdiv(59, 30)));
        $this->assertSame('081804', Totp::codigo($segredo, intdiv(1111111109, 30)));
    }

    public function testAceitaUmPassoDeDiferencaENaoReutiliza(): void
    {
        $s = Totp::gerarSegredo();
        $agora = 1_800_000_000;
        $codigoAnterior = Totp::codigo($s, intdiv($agora, 30) - 1);
        $passo = Totp::verificar($s, $codigoAnterior, $agora);
        $this->assertNotNull($passo);
        $this->assertNull(Totp::verificar($s, $codigoAnterior, $agora, $passo), 'o mesmo código não pode ser usado duas vezes');
        $this->assertNull(Totp::verificar($s, Totp::codigo($s, intdiv($agora, 30) - 3), $agora));
        $this->assertNull(Totp::verificar($s, '12345', $agora));
    }

    public function testUriParaAplicativo(): void
    {
        $this->assertStringStartsWith('otpauth://totp/ERP%20Residencial%3Athiago%40exemplo.com?secret=ABC', Totp::uri('ABC', 'thiago@exemplo.com'));
    }
}
