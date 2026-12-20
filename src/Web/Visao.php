<?php

declare(strict_types=1);

namespace Erp\Web;

use Erp\Core\Util;

/** Layout e componentes de tela. */
final class Visao
{
    public static function e(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function moeda(float|string|null $v): string
    {
        return Util::moeda((float) $v);
    }

    public static function data(?string $d): string
    {
        return $d ? date('d/m/Y', strtotime($d)) : '';
    }

    public static function nomeMes(string $mes): string
    {
        $n = ['01' => 'Janeiro', '02' => 'Fevereiro', '03' => 'Março', '04' => 'Abril', '05' => 'Maio', '06' => 'Junho', '07' => 'Julho',
            '08' => 'Agosto', '09' => 'Setembro', '10' => 'Outubro', '11' => 'Novembro', '12' => 'Dezembro'];
        return $n[substr($mes, 5, 2)] . ' de ' . substr($mes, 0, 4);
    }

    public static function mesCurto(string $mes): string
    {
        return ['01' => 'jan', '02' => 'fev', '03' => 'mar', '04' => 'abr', '05' => 'mai', '06' => 'jun', '07' => 'jul', '08' => 'ago',
            '09' => 'set', '10' => 'out', '11' => 'nov', '12' => 'dez'][substr($mes, 5, 2)] . '/' . substr($mes, 2, 2);
    }

    /** @param array<string|int,string> $opcoes */
    public static function select(string $nome, array $opcoes, mixed $atual, string $vazio = ''): string
    {
        $h = '<select name="' . self::e($nome) . '" id="' . self::e($nome) . '">' . ($vazio !== '' ? '<option value="">' . self::e($vazio) . '</option>' : '');
        foreach ($opcoes as $v => $rotulo) {
            $h .= '<option value="' . self::e($v) . '"' . ((string) $v === (string) $atual ? ' selected' : '') . '>' . self::e($rotulo) . '</option>';
        }
        return $h . '</select>';
    }

    public static function pagina(string $titulo, string $conteudo, bool $menu = true): void
    {
        $u = Http::usuario();
        $app = self::e(Http::app());
        $aviso = Http::pegarAviso();
        $nav = '';
        if ($menu && $u) {
            $itens = ['painel' => 'Painel', 'lancamentos' => 'Lançamentos', 'cartoes' => 'Cartões', 'relatorios' => 'Relatórios'];
            if ($u->admin()) {
                $itens += ['moradores' => 'Moradores', 'certificados' => 'Certificados', 'whatsapp' => 'WhatsApp', 'config' => 'Configurações'];
            }
            $atual = Http::g('p', 'painel');
            foreach ($itens as $k => $r) {
                $nav .= '<a href="?p=' . $k . '"' . ($atual === $k ? ' class="ativo"' : '') . '>' . $r . '</a>';
            }
            $nav = '<input type="checkbox" id="menu-toggle" class="menu-toggle"><label for="menu-toggle" class="menu-botao" aria-label="Menu">☰</label>'
                . '<nav>' . $nav . '<a href="?p=perfil" class="usuario">' . self::e(explode(' ', $u->nome)[0]) . '</a><a href="?p=sair">Sair</a></nav>';
        }
        echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . self::e($titulo) . ' · ' . $app . '</title><meta name="theme-color" content="#0c1621">'
            . '<link rel="icon" href="assets/logo-pequeno.jpg"><link rel="stylesheet" href="assets/estilo.css?v=2"></head><body>'
            . ($menu ? '<header><a href="?p=painel" class="logo"><img src="assets/logo-pequeno.jpg" alt="' . $app . '"></a>' . $nav . '</header>' : '')
            . '<main>' . ($aviso ? '<div class="aviso ' . self::e($aviso[0]) . '">' . self::e($aviso[1]) . '</div>' : '') . $conteudo . '</main>'
            . '<script src="assets/app.js?v=2"></script></body></html>';
    }
}
