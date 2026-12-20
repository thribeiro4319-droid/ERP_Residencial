<?php

declare(strict_types=1);

namespace Erp\WhatsApp;

use Erp\Cadastro\Moradores;
use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Core\Util;
use Erp\Documentos\Evento;
use Erp\Documentos\Extrator;
use Erp\Documentos\Nota;
use Erp\Documentos\Repositorio;
use Erp\Financeiro\Classificador;
use Erp\Financeiro\Lancamentos;

/**
 * Fluxo completo do WhatsApp:
 * webhook -> fila -> download -> documento original -> extração (XML/QR/SEFAZ/IA) -> validação ->
 * classificação -> lançamento -> confirmação de volta pelo WhatsApp (com retentativas).
 */
final class Central
{
    private const MAX_TENTATIVAS = 5;

    /** @var array<string,Provedor> */
    private array $provedores;

    public function __construct(?array $provedores = null, private readonly ?Extrator $extrator = null)
    {
        $this->provedores = $provedores ?? ['waha' => new Waha(), 'meta' => new MetaCloud()];
    }

    public function provedor(string $nome): Provedor
    {
        return $this->provedores[$nome] ?? throw new \InvalidArgumentException("Provedor desconhecido: $nome");
    }

    /**
     * Recebe o corpo do webhook. Só aceita mensagens de números cadastrados como moradores.
     * @return list<int> ids da fila para processar
     */
    public function receber(string $provedorNome, string $corpo, array $cabecalhos): array
    {
        $prov = $this->provedor($provedorNome);
        if (!$prov->assinaturaValida($corpo, array_change_key_case($cabecalhos, CASE_LOWER))) {
            throw new AssinaturaInvalida();
        }
        $ids = [];
        $db = App::db();
        foreach ($prov->mensagens(json_decode($corpo, true) ?: []) as $m) {
            $morador = Moradores::porWhatsapp($m->numero);
            $status = $morador ? 'novo' : 'ignorado';
            $st = $db->prepare('INSERT IGNORE INTO whatsapp_fila (provedor, message_id, remetente, morador_id, tipo, payload, status, erro)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $st->execute([$prov->nome(), $m->id, $m->numero ?: $m->chatId, $morador['id'] ?? null, $m->tipo,
                json_encode($m->paraArray(), JSON_UNESCAPED_UNICODE), $status, $morador ? null : 'Número não cadastrado como morador']);
            if ($st->rowCount() && $morador) {
                $ids[] = (int) $db->lastInsertId();
            }
        }
        return $ids;
    }

    public function processarPendentes(int $limite = 20): int
    {
        $st = App::db()->prepare("SELECT id FROM whatsapp_fila WHERE status IN ('novo','erro') AND tentativas < ?
                                  AND (proxima_tentativa IS NULL OR proxima_tentativa <= NOW()) ORDER BY id LIMIT ?");
        $st->execute([self::MAX_TENTATIVAS, $limite]);
        $n = 0;
        foreach ($st->fetchAll() as $l) {
            $this->processar((int) $l['id']);
            $n++;
        }
        return $n;
    }

    public function processar(int $filaId): void
    {
        $db = App::db();
        // Trava otimista: só um processo pega a mensagem
        $trava = $db->prepare("UPDATE whatsapp_fila SET tentativas = tentativas + 1, status = 'processado' WHERE id = ? AND status IN ('novo','erro')");
        $trava->execute([$filaId]);
        if ($trava->rowCount() === 0) {
            return;
        }
        $st = $db->prepare('SELECT * FROM whatsapp_fila WHERE id = ?');
        $st->execute([$filaId]);
        $linha = $st->fetch();
        $m = MensagemRecebida::deArray(json_decode($linha['payload'], true));
        $moradorId = $linha['morador_id'] !== null ? (int) $linha['morador_id'] : null;
        Auditoria::definirAtor('whatsapp');

        try {
            [$resultado, $texto] = $this->interpretar($m, $moradorId);
            $db->prepare("UPDATE whatsapp_fila SET status = ?, lancamento_id = ?, erro = ?, processado_em = NOW() WHERE id = ?")
                ->execute([$resultado === null ? 'ignorado' : 'processado', $resultado['id'] ?? null, $resultado === null ? 'Sem documento financeiro' : null, $filaId]);
            $this->responder($m, $texto, $filaId);
        } catch (\Throwable $e) {
            App::log('whatsapp', "Fila $filaId: " . $e->getMessage());
            $tent = (int) $linha['tentativas'];
            $esgotou = $tent >= self::MAX_TENTATIVAS;
            $db->prepare("UPDATE whatsapp_fila SET status = 'erro', erro = ?, proxima_tentativa = ? WHERE id = ?")
                ->execute([mb_substr($e->getMessage(), 0, 500), date('Y-m-d H:i:s', time() + 60 * (2 ** $tent)), $filaId]);
            if ($esgotou) {
                $this->responder($m, "⚠️ Não consegui processar seu envio agora. Ele ficou registrado e alguém vai conferir pelo painel.", $filaId);
            }
        } finally {
            Auditoria::definirAtor('sistema');
        }
    }

    /** @return array{0:?array,1:string} resultado do lançamento e texto da resposta */
    private function interpretar(MensagemRecebida $m, ?int $moradorId): array
    {
        $extrator = $this->extrator ?? new Extrator();
        $docId = null;
        if ($m->tipo === 'text') {
            $lido = $extrator->deTexto((string) $m->texto, $moradorId);
            if ($lido !== null) {
                $doc = Repositorio::guardar((string) $m->texto, 'whatsapp', 'texto', 'text/plain', null, $moradorId, $lido->chave);
                $docId = $doc['id'];
            }
        } elseif ($m->tipo === 'image' || $m->tipo === 'document') {
            $arq = $this->provedor($m->provedor)->baixarMidia($m);
            $mime = $arq['mime'] ?: ($m->mime ?? 'application/octet-stream');
            $lido = $extrator->deArquivo($arq['conteudo'], $mime, $m->nomeArquivo, $m->texto, $moradorId);
            $tipoDoc = match (true) {
                $lido instanceof Evento => 'evento',
                $lido instanceof Nota && $lido->tipoDocumento !== null => $lido->tipoDocumento,
                str_starts_with($mime, 'image/') => 'imagem',
                default => 'pdf',
            };
            $doc = Repositorio::guardar($arq['conteudo'], 'whatsapp', $tipoDoc, $mime, $m->nomeArquivo, $moradorId, $lido?->chave);
            $docId = $doc['id'];
            if ($lido === null) {
                // Arquivo sem leitura: guarda e deixa para conferir
                $lido = new Nota();
                $lido->descricao = 'Arquivo recebido pelo WhatsApp (conferir)';
            }
        } else {
            return [null, 'Olá! Envie a foto do cupom, o PDF ou XML da nota, o link do QR Code ou um comprovante que eu lanço para você.'];
        }

        if ($lido === null) {
            return [null, 'Não encontrei nota fiscal nem comprovante nessa mensagem. Envie a foto do cupom, o PDF/XML da nota ou o link do QR Code.'];
        }
        if ($lido instanceof Evento) {
            $n = $lido->tipo === 'cancelamento' ? Lancamentos::cancelarPorChave($lido->chave, 'evento enviado pelo WhatsApp') : 0;
            return [null, $n ? '🚫 Nota cancelada: o lançamento foi marcado como cancelado.' : 'Recebi o evento da nota, mas não havia lançamento para alterar.'];
        }

        self::aplicarLegenda($lido, $m->tipo === 'text' ? null : $m->texto);
        $r = Lancamentos::registrarNota($lido, 'whatsapp', $moradorId, $docId, $m->numero);
        $l = Lancamentos::buscar($r['id']);
        return [$r, Mensagens::confirmacao($l, $r)];
    }

    /** Legenda escrita junto com a foto/arquivo: "3x no cartão", "pix", "débito", "dinheiro". */
    public static function aplicarLegenda(Nota $nota, ?string $legenda): void
    {
        $t = Classificador::normalizar((string) $legenda);
        if ($t === '') {
            return;
        }
        if (preg_match('/\b(\d{1,2})\s*x\b/', $t, $p) && (int) $p[1] >= 1 && (int) $p[1] <= 48) {
            $nota->parcelas = (int) $p[1];
            $nota->formaPagamento = 'credito';
        } elseif (str_contains($t, 'credito') || str_contains($t, 'cartao')) {
            $nota->formaPagamento = 'credito';
        }
        if (str_contains($t, 'debito')) {
            $nota->formaPagamento = 'debito';
        } elseif (str_contains($t, 'pix')) {
            $nota->formaPagamento = 'pix';
        } elseif (str_contains($t, 'dinheiro')) {
            $nota->formaPagamento = 'dinheiro';
        }
    }

    private function responder(MensagemRecebida $m, string $texto, int $filaId): void
    {
        if (App::opcao('whatsapp_confirmar', '1') !== '1') {
            return;
        }
        App::db()->prepare('INSERT INTO whatsapp_saida (para, texto) VALUES (?, ?)')->execute([$m->provedor . '|' . $m->chatId, $texto]);
        App::db()->prepare('UPDATE whatsapp_fila SET resposta_enviada = 1 WHERE id = ?')->execute([$filaId]);
        $this->enviarPendentes(5);
    }

    /** Envia as confirmações pendentes, com retentativa (1, 2, 4, 8... minutos). */
    public function enviarPendentes(int $limite = 20): int
    {
        $db = App::db();
        $st = $db->prepare("SELECT * FROM whatsapp_saida WHERE status IN ('pendente','erro') AND tentativas < ?
                            AND (proxima_tentativa IS NULL OR proxima_tentativa <= NOW()) ORDER BY id LIMIT ?");
        $st->execute([self::MAX_TENTATIVAS, $limite]);
        $ok = 0;
        foreach ($st->fetchAll() as $s) {
            [$prov, $chat] = explode('|', $s['para'], 2);
            try {
                $this->provedor($prov)->enviarTexto($chat, $s['texto']);
                $db->prepare("UPDATE whatsapp_saida SET status = 'enviado', tentativas = tentativas + 1, enviado_em = NOW(), erro = NULL WHERE id = ?")->execute([$s['id']]);
                $ok++;
            } catch (\Throwable $e) {
                $t = (int) $s['tentativas'] + 1;
                $db->prepare("UPDATE whatsapp_saida SET status = 'erro', tentativas = ?, erro = ?, proxima_tentativa = ? WHERE id = ?")
                    ->execute([$t, mb_substr($e->getMessage(), 0, 500), date('Y-m-d H:i:s', time() + 60 * (2 ** ($t - 1))), $s['id']]);
                App::log('whatsapp', "Envio {$s['id']} falhou: " . $e->getMessage());
            }
        }
        return $ok;
    }
}
