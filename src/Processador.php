<?php

declare(strict_types=1);

namespace Erp;

/** Transforma cada mensagem recebida no WhatsApp em um lançamento. */
final class Processador
{
    private const MAX_TENTATIVAS = 3;

    public static function processarPendentes(int $limite = 20): int
    {
        $st = App::db()->prepare("SELECT id FROM whatsapp_fila WHERE status IN ('novo','erro') AND tentativas < ? ORDER BY id LIMIT ?");
        $st->execute([self::MAX_TENTATIVAS, $limite]);
        $n = 0;
        foreach ($st->fetchAll() as $linha) {
            self::processar((int) $linha['id']);
            $n++;
        }
        return $n;
    }

    public static function processar(int $filaId): void
    {
        $db = App::db();
        // Trava a linha para não processar duas vezes (webhook + cron ao mesmo tempo)
        $trava = $db->prepare("UPDATE whatsapp_fila SET tentativas = tentativas + 1, status = 'processado'
                               WHERE id = ? AND status IN ('novo','erro')");
        $trava->execute([$filaId]);
        if ($trava->rowCount() === 0) {
            return;
        }
        $linha = $db->query('SELECT * FROM whatsapp_fila WHERE id = ' . $filaId)->fetch();
        $msg = json_decode($linha['payload'], true);

        try {
            [$nota, $arquivo] = self::extrair($msg);
            if ($nota === null) {
                $db->prepare("UPDATE whatsapp_fila SET status = 'ignorado', erro = ?, processado_em = NOW() WHERE id = ?")
                    ->execute(['Nenhuma nota ou cupom encontrado na mensagem', $filaId]);
                return;
            }
            $r = Lancamentos::salvarNota($nota, 'whatsapp', $linha['remetente'], $arquivo);
            $db->prepare("UPDATE whatsapp_fila SET status = 'processado', lancamento_id = ?, erro = NULL, processado_em = NOW() WHERE id = ?")
                ->execute([$r['id'], $filaId]);
        } catch (\Throwable $e) {
            App::log('whatsapp', "Fila $filaId: " . $e->getMessage());
            $db->prepare("UPDATE whatsapp_fila SET status = 'erro', erro = ? WHERE id = ?")
                ->execute([mb_substr($e->getMessage(), 0, 500), $filaId]);
        }
    }

    /** @return array{0:?Nota,1:?string} nota e caminho do arquivo salvo */
    private static function extrair(array $msg): array
    {
        $tipo = $msg['type'] ?? '';
        $categorias = array_column(Lancamentos::categorias(), 'nome');

        if ($tipo === 'text') {
            return [self::deTexto((string) ($msg['text']['body'] ?? '')), null];
        }

        if ($tipo === 'image' || $tipo === 'document') {
            $midia = $msg[$tipo];
            $baixado = WhatsApp::baixarMidia((string) $midia['id']);
            $nomeOriginal = (string) ($midia['filename'] ?? '');
            $mime = strtolower(explode(';', $baixado['mime'])[0]);
            $arquivo = self::salvarArquivo($baixado['conteudo'], $mime, $nomeOriginal);
            $legenda = (string) ($midia['caption'] ?? '');

            // XML da nota: leitura exata
            if (str_contains($mime, 'xml') || str_ends_with(strtolower($nomeOriginal), '.xml')) {
                return [LeitorXml::ler($baixado['conteudo']), $arquivo];
            }

            $nota = $legenda !== '' ? self::deTexto($legenda) : null;

            // Foto: tenta o QR Code primeiro (dados oficiais da SEFAZ)
            if (str_starts_with($mime, 'image/') && ($nota === null || !$nota->completa())) {
                $qr = LeitorQr::ler($baixado['conteudo']);
                if ($qr) {
                    $doQr = self::deTexto($qr);
                    if ($doQr) {
                        $nota ? $nota->completarCom($doQr) : $nota = $doQr;
                    }
                }
            }

            // Ainda faltando dados: lê a imagem/PDF com IA
            if (($nota === null || !$nota->completa() || $nota->itens === [])
                && (str_starts_with($mime, 'image/') || $mime === 'application/pdf')) {
                $daIa = LeitorIA::ler($baixado['conteudo'], $mime, $categorias);
                if ($daIa) {
                    $nota ? $nota->completarCom($daIa) : $nota = $daIa;
                }
            }

            // Sem leitura nenhuma: guarda como pendente para lançar à mão
            if ($nota === null) {
                $nota = new Nota();
                $nota->descricao = 'Arquivo recebido pelo WhatsApp (conferir)';
            }
            return [$nota, $arquivo];
        }

        return [null, null];
    }

    /** Texto com link do QR Code ou chave de acesso. */
    private static function deTexto(string $texto): ?Nota
    {
        $url = PortalNfce::acharUrl($texto);
        if ($url) {
            return PortalNfce::consultar($url);
        }
        $chave = Util::acharChave($texto);
        if (!$chave) {
            return null;
        }
        // NF-e (modelo 55) emitida contra o CPF: busca o resumo na SEFAZ
        if (substr($chave, 20, 2) === '55' && Sefaz::configurada()) {
            try {
                $nota = Sefaz::consultarChave($chave);
                if ($nota) {
                    return $nota;
                }
            } catch (\Throwable $e) {
                App::log('sefaz', "Consulta da chave $chave: " . $e->getMessage());
            }
        }
        $nota = new Nota();
        $nota->chave = $chave;
        $nota->descricao = 'Chave recebida pelo WhatsApp (conferir valor)';
        return $nota;
    }

    private static function salvarArquivo(string $conteudo, string $mime, string $nomeOriginal): string
    {
        $ext = match (true) {
            $mime === 'image/png' => 'png',
            $mime === 'image/webp' => 'webp',
            str_starts_with($mime, 'image/') => 'jpg',
            $mime === 'application/pdf' => 'pdf',
            str_contains($mime, 'xml'), str_ends_with(strtolower($nomeOriginal), '.xml') => 'xml',
            default => 'bin',
        };
        $rel = date('Y/m/') . bin2hex(random_bytes(8)) . ".$ext";
        $abs = App::raiz() . '/storage/arquivos/' . $rel;
        @mkdir(dirname($abs), 0750, true);
        file_put_contents($abs, $conteudo);
        return $rel;
    }
}
