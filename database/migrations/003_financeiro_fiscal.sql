-- v2: documentos originais, receitas/despesas, cartões, certificados, NSU por CPF/serviço

ALTER TABLE categorias
    ADD COLUMN tipo ENUM('despesa','receita') NOT NULL DEFAULT 'despesa' AFTER nome;

INSERT IGNORE INTO categorias (nome, tipo, palavras_chave) VALUES
('Salário', 'receita', 'salario,folha,pagamento de salario'),
('Aluguel recebido', 'receita', 'aluguel'),
('Outras receitas', 'receita', NULL),
('Educação', 'despesa', 'escola,colegio,faculdade,curso,livraria'),
('Lazer', 'despesa', 'cinema,teatro,ingresso,streaming,netflix,spotify');

CREATE TABLE documentos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    morador_id INT NULL,
    origem ENUM('whatsapp','sefaz','adn','upload') NOT NULL,
    tipo VARCHAR(20) NOT NULL COMMENT 'nfe, nfce, nfse, evento, resumo, pdf, imagem, comprovante, texto',
    mime VARCHAR(100) NULL,
    nome_original VARCHAR(255) NULL,
    sha256 CHAR(64) NOT NULL,
    chave_acesso VARCHAR(50) NULL,
    caminho VARCHAR(255) NOT NULL,
    tamanho INT NOT NULL,
    recebido_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reter_ate DATE NOT NULL,
    UNIQUE KEY uk_doc_hash (sha256),
    KEY idx_doc_chave (chave_acesso),
    CONSTRAINT fk_doc_morador FOREIGN KEY (morador_id) REFERENCES moradores(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cartoes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    morador_id INT NULL,
    nome VARCHAR(60) NOT NULL,
    final4 CHAR(4) NULL,
    dia_fechamento TINYINT NOT NULL,
    dia_vencimento TINYINT NOT NULL,
    limite DECIMAL(12,2) NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT fk_cartao_morador FOREIGN KEY (morador_id) REFERENCES moradores(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE faturas_pagas (
    cartao_id INT NOT NULL,
    mes CHAR(7) NOT NULL COMMENT 'AAAA-MM do vencimento',
    valor DECIMAL(12,2) NOT NULL,
    pago_em DATE NOT NULL,
    PRIMARY KEY (cartao_id, mes),
    CONSTRAINT fk_fatura_cartao FOREIGN KEY (cartao_id) REFERENCES cartoes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE lancamentos
    ADD COLUMN morador_id INT NULL AFTER id,
    ADD COLUMN tipo ENUM('despesa','receita') NOT NULL DEFAULT 'despesa' AFTER morador_id,
    ADD COLUMN documento_id INT NULL,
    ADD COLUMN forma_pagamento ENUM('dinheiro','pix','debito','credito','boleto','transferencia','outro') NULL,
    ADD COLUMN cartao_id INT NULL,
    ADD COLUMN compra_id CHAR(16) NULL COMMENT 'agrupa as parcelas de uma compra',
    ADD COLUMN parcela TINYINT NOT NULL DEFAULT 1,
    ADD COLUMN parcelas TINYINT NOT NULL DEFAULT 1,
    ADD COLUMN fatura_mes CHAR(7) NULL,
    ADD COLUMN vencimento DATE NULL,
    ADD COLUMN pago TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN pago_em DATE NULL,
    ADD COLUMN classificado_por VARCHAR(20) NULL COMMENT 'regra_cnpj, palavra, ia, usuario',
    ADD COLUMN cancelado_em DATETIME NULL,
    ADD COLUMN atualizado_em DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    MODIFY COLUMN status ENUM('confirmado','pendente','cancelado') NOT NULL DEFAULT 'confirmado',
    MODIFY COLUMN origem ENUM('manual','whatsapp','sefaz','adn') NOT NULL DEFAULT 'manual',
    MODIFY COLUMN chave_acesso VARCHAR(50) NULL,
    DROP INDEX uk_chave,
    ADD UNIQUE KEY uk_chave_parcela (chave_acesso, parcela),
    ADD KEY idx_lanc_morador (morador_id, data),
    ADD KEY idx_lanc_fatura (cartao_id, fatura_mes),
    ADD CONSTRAINT fk_lanc_morador FOREIGN KEY (morador_id) REFERENCES moradores(id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_lanc_doc FOREIGN KEY (documento_id) REFERENCES documentos(id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_lanc_cartao FOREIGN KEY (cartao_id) REFERENCES cartoes(id) ON DELETE SET NULL;

-- Regras de classificação (manuais ou aprendidas com as correções)
CREATE TABLE regras_classificacao (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tipo ENUM('cnpj','palavra') NOT NULL,
    valor VARCHAR(120) NOT NULL,
    categoria_id INT NOT NULL,
    origem ENUM('manual','aprendida') NOT NULL DEFAULT 'manual',
    usos INT NOT NULL DEFAULT 0,
    UNIQUE KEY uk_regra (tipo, valor),
    CONSTRAINT fk_regra_cat FOREIGN KEY (categoria_id) REFERENCES categorias(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE certificados (
    id INT AUTO_INCREMENT PRIMARY KEY,
    morador_id INT NOT NULL,
    titular VARCHAR(200) NOT NULL,
    documento VARCHAR(14) NOT NULL,
    valido_de DATETIME NOT NULL,
    valido_ate DATETIME NOT NULL,
    pfx_cripto MEDIUMTEXT NOT NULL,
    senha_cripto TEXT NOT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cert_morador FOREIGN KEY (morador_id) REFERENCES moradores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Controle independente de NSU por CPF, serviço e ambiente
CREATE TABLE nsu_controle (
    morador_id INT NOT NULL,
    servico ENUM('nfe','nfse') NOT NULL,
    ambiente TINYINT NOT NULL COMMENT '1 produção, 2 homologação',
    ult_nsu BIGINT NOT NULL DEFAULT 0,
    max_nsu BIGINT NOT NULL DEFAULT 0,
    bloqueado_ate DATETIME NULL,
    falhas_seguidas INT NOT NULL DEFAULT 0,
    ultima_execucao DATETIME NULL,
    ultimo_status VARCHAR(255) NULL,
    PRIMARY KEY (morador_id, servico, ambiente),
    CONSTRAINT fk_nsu_morador FOREIGN KEY (morador_id) REFERENCES moradores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE sefaz_controle;

ALTER TABLE whatsapp_fila
    ADD COLUMN provedor VARCHAR(10) NOT NULL DEFAULT 'waha' AFTER id,
    ADD COLUMN morador_id INT NULL AFTER remetente,
    ADD COLUMN proxima_tentativa DATETIME NULL,
    ADD COLUMN resposta_enviada TINYINT(1) NOT NULL DEFAULT 0;

-- Mensagens de confirmação a enviar, com retentativas
CREATE TABLE whatsapp_saida (
    id INT AUTO_INCREMENT PRIMARY KEY,
    para VARCHAR(30) NOT NULL,
    texto TEXT NOT NULL,
    status ENUM('pendente','enviado','erro') NOT NULL DEFAULT 'pendente',
    tentativas INT NOT NULL DEFAULT 0,
    proxima_tentativa DATETIME NULL,
    erro VARCHAR(500) NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    enviado_em DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
