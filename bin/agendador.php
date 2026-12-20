<?php

declare(strict_types=1);

/**
 * Agendador (roda sempre, em um container próprio):
 *  - a cada minuto: processa mensagens do WhatsApp pendentes e reenvia confirmações que falharam;
 *  - a cada hora: busca NF-e (SEFAZ) e NFS-e (ADN) de cada morador;
 *  - uma vez por dia: retenção de documentos (LGPD), conferência da auditoria e aviso de certificado vencendo.
 * Uso: php bin/agendador.php           (contínuo)
 *      php bin/agendador.php --uma-vez (executa tudo uma vez e sai)
 */
require dirname(__DIR__) . '/vendor/autoload.php';

use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Documentos\Repositorio;
use Erp\Fiscal\Sincronizador;
use Erp\WhatsApp\Central;

App::iniciar();
$umaVez = in_array('--uma-vez', $argv, true);
$ultimaHora = $ultimoDia = '';

$tarefa = static function (string $nome, callable $f): void {
    try {
        $r = $f();
        if ($r) {
            $linha = is_array($r) ? implode(' | ', $r) : (string) $r;
            App::log('agendador', "$nome: $linha");
            echo date('H:i:s') . " $nome: $linha\n";
        }
    } catch (\Throwable $e) {
        App::log('agendador', "$nome falhou: " . $e->getMessage());
        echo date('H:i:s') . " $nome falhou: {$e->getMessage()}\n";
    }
};

do {
    $inicio = time();
    $central = new Central();
    $tarefa('whatsapp', fn () => ($n = $central->processarPendentes()) ? "$n mensagem(ns) processada(s)" : null);
    $tarefa('confirmacoes', fn () => ($n = $central->enviarPendentes()) ? "$n confirmação(ões) enviada(s)" : null);

    if ($umaVez || date('Y-m-d H') !== $ultimaHora) {
        $ultimaHora = date('Y-m-d H');
        Auditoria::definirAtor('sefaz');
        $tarefa('fiscal', fn () => (new Sincronizador())->executar());
        Auditoria::definirAtor('sistema');
    }

    if ($umaVez || (date('Y-m-d') !== $ultimoDia && (int) date('G') >= 3)) {
        $ultimoDia = date('Y-m-d');
        $tarefa('retencao', fn () => ($n = Repositorio::aplicarRetencao()) ? "$n documento(s) expurgado(s)" : null);
        $tarefa('auditoria', function () {
            $v = Auditoria::verificar();
            return $v['ok'] ? null : 'TRILHA ALTERADA a partir do registro #' . $v['quebra_em'];
        });
        $tarefa('certificados', function () {
            $avisos = [];
            $st = App::db()->query("SELECT c.valido_ate, m.nome, m.whatsapp FROM certificados c JOIN moradores m ON m.id = c.morador_id
                                    WHERE c.ativo = 1 AND DATEDIFF(c.valido_ate, NOW()) IN (30, 15, 7, 1)");
            foreach ($st->fetchAll() as $c) {
                if ($c['whatsapp'] && App::opcao('whatsapp_confirmar', '1') === '1') {
                    $prov = App::opcao('whatsapp_provedor', 'waha');
                    $chat = $prov === 'waha' ? $c['whatsapp'] . '@c.us' : $c['whatsapp'];
                    App::db()->prepare('INSERT INTO whatsapp_saida (para, texto) VALUES (?, ?)')->execute([
                        "$prov|$chat", '🔐 Seu certificado digital (e-CPF A1) vence em ' . date('d/m/Y', strtotime($c['valido_ate']))
                        . '. Renove e importe o novo no ERP para não parar a busca de notas fiscais.',
                    ]);
                }
                $avisos[] = "certificado de {$c['nome']} vence em {$c['valido_ate']}";
            }
            return $avisos;
        });
    }

    if (!$umaVez) {
        sleep(max(5, 60 - (time() - $inicio)));
    }
} while (!$umaVez);
