<?php
// Copie este arquivo para config/config.php e preencha.
// NUNCA envie o config.php, o certificado ou a senha para o GitHub ou para o chat.
// No cPanel, deixe a pasta do projeto FORA de public_html; só a pasta public/ fica acessível.

return [
    'app' => [
        'nome' => 'ERP Residencial · Família Ribeiro',
        'fuso' => 'America/Sao_Paulo',
        // Gere com: php -r "echo password_hash('SUA_SENHA', PASSWORD_DEFAULT);"
        'senha_hash' => '',
    ],

    'db' => [
        'dsn' => 'mysql:host=localhost;dbname=USUARIO_erp;charset=utf8mb4',
        'usuario' => 'USUARIO_erp',
        'senha' => '',
    ],

    // WhatsApp Cloud API (Meta) - developers.facebook.com
    'whatsapp' => [
        'verify_token' => '',      // texto livre que você escolhe e repete no painel da Meta
        'app_secret' => '',        // "Chave secreta do app" (valida a assinatura do webhook)
        'access_token' => '',      // token permanente de um usuário do sistema
        'graph_version' => 'v23.0',
        // Só aceita mensagens destes números (DDI+DDD+número, só dígitos). Vazio = aceita qualquer um.
        'remetentes_permitidos' => ['5511999999999'],
    ],

    // SEFAZ - Distribuição de DF-e com certificado A1 (e-CPF)
    'sefaz' => [
        'ativo' => true,
        'ambiente' => 1,                 // 1 = produção, 2 = homologação
        'uf' => 'SP',                    // UF do titular do certificado
        'documento' => '',               // CPF do titular, só dígitos
        'nome' => '',                    // nome do titular
        'certificado_arquivo' => __DIR__ . '/../storage/certificado/certificado.pfx',
        'certificado_senha' => '',       // preencha direto no servidor
        // Envia "Ciência da Operação" para baixar o XML completo (com itens) das NF-e.
        'manifestar_ciencia' => false,
    ],

    // Leitura de fotos e PDFs de cupons/notas com IA (opcional, mas recomendado).
    // Chave em console.anthropic.com. Sem chave, a foto vira um lançamento pendente.
    'ia' => [
        'anthropic_api_key' => '',
        'modelo' => 'claude-opus-5-5',
    ],
];
