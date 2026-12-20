<?php

declare(strict_types=1);

// Cria o primeiro administrador: php bin/criar-admin.php
require dirname(__DIR__) . '/vendor/autoload.php';

use Erp\Auth\Autenticacao;
use Erp\Core\App;
use Erp\Core\Auditoria;

App::iniciar();
Auditoria::definirAtor('instalacao');

$ler = static function (string $rotulo, bool $oculto = false): string {
    echo $rotulo;
    if ($oculto && DIRECTORY_SEPARATOR === '/' && posix_isatty(STDIN)) {
        shell_exec('stty -echo');
        $v = trim((string) fgets(STDIN));
        shell_exec('stty echo');
        echo PHP_EOL;
        return $v;
    }
    return trim((string) fgets(STDIN));
};

$nome = $ler('Nome: ');
$email = $ler('E-mail: ');
$cpf = $ler('CPF (opcional, para buscar as notas fiscais): ');
$whats = $ler('WhatsApp com DDD (opcional): ');
$senha = $ler('Senha (mín. 10, letras e números): ', true);
if ($senha !== $ler('Repita a senha: ', true)) {
    fwrite(STDERR, "As senhas não conferem.\n");
    exit(1);
}
try {
    $morador = Erp\Cadastro\Moradores::salvar(null, ['nome' => $nome, 'cpf' => $cpf ?: null, 'whatsapp' => $whats ?: null, 'email' => $email,
        'uf' => 'SP', 'autoriza_busca_fiscal' => $cpf !== '', 'ativo' => true], null);
    $id = Autenticacao::criarUsuario($nome, $email, $senha, 'admin', $morador);
    echo "Administrador criado (#$id). No primeiro login você vai cadastrar a verificação em duas etapas.\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'Erro: ' . $e->getMessage() . "\n");
    exit(1);
}
