<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Web\Http;
use Erp\Web\Paginas\Acesso;
use Erp\Web\Paginas\Admin;
use Erp\Web\Paginas\Financeiro;
use Erp\Web\Visao;

App::iniciar();
Http::iniciarSessao();

$p = (string) Http::g('p', 'painel');

$publicas = [
    'login' => [Acesso::class, 'login'],
    'mfa' => [Acesso::class, 'mfa'],
    'mfa-configurar' => [Acesso::class, 'configurarMfa'],
    'sair' => [Acesso::class, 'sair'],
];
$protegidas = [
    'painel' => [Financeiro::class, 'painel'],
    'lancamentos' => [Financeiro::class, 'lancamentos'],
    'editar' => [Financeiro::class, 'editar'],
    'salvar' => [Financeiro::class, 'salvar'],
    'cancelar' => [Financeiro::class, 'cancelar'],
    'documento' => [Financeiro::class, 'documento'],
    'relatorios' => [Financeiro::class, 'relatorios'],
    'csv' => [Financeiro::class, 'csv'],
    'cartoes' => [Financeiro::class, 'cartoes'],
    'perfil' => [Acesso::class, 'perfil'],
    'moradores' => [Admin::class, 'moradores'],
    'lgpd' => [Admin::class, 'lgpd'],
    'usuarios' => [Admin::class, 'usuarios'],
    'certificados' => [Admin::class, 'certificados'],
    'whatsapp' => [Admin::class, 'whatsapp'],
    'config' => [Admin::class, 'config'],
    'auditoria' => [Admin::class, 'auditoria'],
];

try {
    if (isset($publicas[$p])) {
        ($publicas[$p])();
        exit;
    }
    $u = Http::usuario();
    if ($u === null) {
        Http::ir('?p=login');
    }
    Auditoria::definirAtor('usuario', $u->id);
    if (!isset($protegidas[$p])) {
        http_response_code(404);
        Visao::pagina('Não encontrado', '<div class="card"><h2>Página não encontrada</h2></div>');
        exit;
    }
    ($protegidas[$p])();
} catch (\Throwable $e) {
    $ref = bin2hex(random_bytes(4));
    App::log('erros', "[$ref] " . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    Visao::pagina('Erro', '<div class="card"><h2>Algo deu errado</h2><p>O erro foi registrado (referência ' . $ref . '). Tente de novo em instantes.</p></div>', Http::usuario() !== null);
}
