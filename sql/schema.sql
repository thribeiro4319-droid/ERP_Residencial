-- ERP Residencial - estrutura do banco (MySQL/MariaDB)
-- Importe pelo phpMyAdmin do cPanel.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS categorias (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(60) NOT NULL UNIQUE,
    palavras_chave VARCHAR(500) NULL COMMENT 'separadas por vírgula, usadas para sugerir a categoria'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO categorias (nome, palavras_chave) VALUES
('Mercado', 'supermercado,mercado,atacad,hortifruti,padaria,acougue,açougue,assai,atacadao,carrefour,pao de acucar'),
('Farmácia', 'farmacia,drogaria,droga,raia,pacheco,panvel,pague menos'),
('Combustível', 'posto,combustivel,gasolina,etanol,diesel,shell,ipiranga,petrobras'),
('Restaurante', 'restaurante,lanchonete,pizzaria,bar ,ifood,burger,cafe'),
('Casa e manutenção', 'material de construcao,construcao,leroy,telhanorte,ferragens,eletrica,tintas'),
('Contas e serviços', 'energia,agua,saneamento,telefone,internet,telecom,gas'),
('Saúde', 'clinica,laboratorio,hospital,odonto,medic'),
('Vestuário', 'roupa,calcados,moda,renner,riachuelo,c&a'),
('Eletrônicos', 'eletronic,magazine,casas bahia,fast shop,amazon,mercado livre,kabum'),
('Outros', NULL);

CREATE TABLE IF NOT EXISTS lancamentos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    data DATE NOT NULL,
    estabelecimento VARCHAR(160) NULL,
    cnpj_emitente VARCHAR(14) NULL,
    descricao VARCHAR(255) NULL,
    valor DECIMAL(12,2) NOT NULL DEFAULT 0,
    categoria_id INT NULL,
    origem ENUM('manual','whatsapp','sefaz') NOT NULL DEFAULT 'manual',
    modelo CHAR(2) NULL COMMENT '55 = NF-e, 65 = NFC-e (cupom)',
    chave_acesso CHAR(44) NULL,
    status ENUM('confirmado','pendente') NOT NULL DEFAULT 'confirmado',
    enviado_por VARCHAR(30) NULL,
    arquivo VARCHAR(255) NULL,
    observacao VARCHAR(500) NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_chave (chave_acesso),
    KEY idx_data (data),
    CONSTRAINT fk_lanc_cat FOREIGN KEY (categoria_id) REFERENCES categorias(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS itens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    lancamento_id INT NOT NULL,
    descricao VARCHAR(255) NOT NULL,
    quantidade DECIMAL(12,4) NULL,
    valor_unitario DECIMAL(12,4) NULL,
    valor_total DECIMAL(12,2) NULL,
    CONSTRAINT fk_item_lanc FOREIGN KEY (lancamento_id) REFERENCES lancamentos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS whatsapp_fila (
    id INT AUTO_INCREMENT PRIMARY KEY,
    message_id VARCHAR(120) NOT NULL UNIQUE,
    remetente VARCHAR(30) NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    payload JSON NOT NULL,
    status ENUM('novo','processado','erro','ignorado') NOT NULL DEFAULT 'novo',
    lancamento_id INT NULL,
    erro VARCHAR(500) NULL,
    tentativas INT NOT NULL DEFAULT 0,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processado_em DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sefaz_controle (
    id TINYINT PRIMARY KEY,
    ult_nsu BIGINT NOT NULL DEFAULT 0,
    max_nsu BIGINT NOT NULL DEFAULT 0,
    bloqueado_ate DATETIME NULL,
    ultima_execucao DATETIME NULL,
    ultimo_status VARCHAR(255) NULL
) ENGINE=InnoDB;

INSERT IGNORE INTO sefaz_controle (id) VALUES (1);
