<?php

declare(strict_types=1);

namespace Erp\Documentos;

use Erp\Core\App;

use Zxing\QrReader;

/** Tenta ler o QR Code de uma foto de cupom. */
final class LeitorQr
{
    public static function ler(string $conteudoImagem): ?string
    {
        try {
            $img = @imagecreatefromstring($conteudoImagem);
            if ($img === false) {
                return null;
            }
            // Fotos de celular são grandes; reduzir ajuda o leitor e economiza memória.
            $largura = imagesx($img);
            if ($largura > 1600) {
                $img = imagescale($img, 1600) ?: $img;
            }
            $texto = (new QrReader($img, QrReader::SOURCE_TYPE_RESOURCE))->text();
            return is_string($texto) && $texto !== '' ? $texto : null;
        } catch (\Throwable $e) {
            App::log('qr', 'Falha ao ler QR: ' . $e->getMessage());
            return null;
        }
    }
}
