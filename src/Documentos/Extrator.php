<?php

declare(strict_types=1);

namespace Erp\Documentos;

use Erp\Core\App;
use Erp\Core\Util;
use Erp\Fiscal\DistribuicaoNFe;

/**
 * Descobre o que é o documento recebido e extrai os dados, do jeito mais confiável para o menos:
 *  XML oficial -> QR Code / link da NFC-e (página da SEFAZ) -> chave na SEFAZ (NF-e) -> IA (foto/PDF).
 */
final class Extrator
{
    public function __construct(private readonly ?DistribuicaoNFe $dist = null)
    {
    }

    /** Texto: link do QR Code ou chave de acesso. */
    public function deTexto(string $texto, ?int $moradorId): ?Nota
    {
        $url = PortalNfce::acharUrl($texto);
        if ($url) {
            return PortalNfce::consultar($url);
        }
        $chave = Util::acharChave($texto);
        if (!$chave) {
            return null;
        }
        if (substr($chave, 20, 2) === '55' && $moradorId) {
            try {
                $nota = ($this->dist ?? new DistribuicaoNFe())->porChave($moradorId, (int) App::opcao('fiscal_ambiente', '2'), $chave);
                if ($nota) {
                    return $nota;
                }
            } catch (\Throwable $e) {
                App::log('sefaz', "Consulta da chave $chave: " . $e->getMessage());
            }
        }
        $n = new Nota();
        $n->chave = $chave;
        $n->fonte = 'texto';
        $n->tipoDocumento = substr($chave, 20, 2) === '65' ? 'nfce' : 'nfe';
        $n->descricao = 'Chave recebida (conferir valor)';
        return $n;
    }

    /** Arquivo: XML, imagem ou PDF. */
    public function deArquivo(string $conteudo, string $mime, ?string $nome, ?string $legenda, ?int $moradorId): Nota|Evento|null
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));
        $nomeMin = strtolower((string) $nome);

        if (str_contains($mime, 'xml') || str_ends_with($nomeMin, '.xml') || str_starts_with(ltrim($conteudo), '<?xml')) {
            return LeitorXml::ler($conteudo);
        }

        $nota = ($legenda !== null && trim($legenda) !== '') ? $this->deTexto($legenda, $moradorId) : null;

        if (str_starts_with($mime, 'image/') && ($nota === null || !$nota->completa())) {
            $qr = LeitorQr::ler($conteudo);
            if ($qr && ($doQr = $this->deTexto($qr, $moradorId))) {
                $nota ? $nota->completarCom($doQr) : $nota = $doQr;
            }
        }

        $ehImagemOuPdf = str_starts_with($mime, 'image/') || $mime === 'application/pdf' || str_ends_with($nomeMin, '.pdf');
        if ($ehImagemOuPdf && ($nota === null || !$nota->completa() || $nota->itens === [])) {
            $categorias = array_column(App::db()->query('SELECT nome FROM categorias ORDER BY nome')->fetchAll(), 'nome');
            $ia = LeitorIA::ler($conteudo, str_ends_with($nomeMin, '.pdf') ? 'application/pdf' : $mime, $categorias);
            if ($ia) {
                if ($nota) {
                    $nota->completarCom($ia);
                    $nota->tipoLancamento = $ia->tipoLancamento;
                } else {
                    $nota = $ia;
                }
            }
        }
        return $nota;
    }
}
