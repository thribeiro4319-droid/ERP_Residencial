-- v2: moradores, usuários, MFA, permissões, auditoria, cofre de segredos

CREATE TABLE moradores (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(120) NOT NULL,
    cpf CHAR(11) NULL,
    whatsapp VARCHAR(20) NULL COMMENT 'DDI+DDD+número, só dígitos',
    email VARCHAR(160) NULL,
    uf CHAR(2) NOT NULL DEFAULT 'SP' COMMENT 'UF do morador (usada na distribuição DF-e)',
    autoriza_busca_fiscal TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'consentimento LGPD para buscar notas do CPF',
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_morador_cpf (cpf),
    UNIQUE KEY uk_morador_whatsapp (whatsapp)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE usuarios (
    id INT AUTO_INCREMENT PRIMARY KEY,
    morador_id INT NULL,
    nome VARCHAR(120) NOT NULL,
    email VARCHAR(160) NOT NULL,
    senha_hash VARCHAR(255) NOT NULL,
    papel ENUM('admin','morador','leitura') NOT NULL DEFAULT 'morador',
    mfa_segredo_cripto TEXT NULL,
    mfa_ativo TINYINT(1) NOT NULL DEFAULT 0,
    mfa_ultimo_passo BIGINT NULL COMMENT 'impede reutilizar o mesmo código',
    falhas_login INT NOT NULL DEFAULT 0,
    bloqueado_ate DATETIME NULL,
    ultimo_login DATETIME NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_usuario_email (email),
    CONSTRAINT fk_usuario_morador FOREIGN KEY (morador_id) REFERENCES moradores(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Autorização explícita para um usuário ver/editar os dados de outro morador
CREATE TABLE permissoes (
    usuario_id INT NOT NULL,
    morador_id INT NOT NULL,
    nivel ENUM('ver','editar') NOT NULL DEFAULT 'ver',
    concedido_por INT NULL,
    concedido_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (usuario_id, morador_id),
    CONSTRAINT fk_perm_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    CONSTRAINT fk_perm_morador FOREIGN KEY (morador_id) REFERENCES moradores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trilha de auditoria (somente inclusão)
CREATE TABLE auditoria (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NULL,
    ator VARCHAR(60) NOT NULL COMMENT 'usuario, whatsapp, sefaz, adn, sistema',
    acao VARCHAR(60) NOT NULL,
    entidade VARCHAR(40) NULL,
    entidade_id BIGINT NULL,
    dados MEDIUMTEXT NULL,
    ip VARCHAR(45) NULL,
    hash_anterior CHAR(64) NULL,
    hash CHAR(64) NOT NULL COMMENT 'encadeia os registros para detectar alteração',
    criado_em DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    KEY idx_aud_entidade (entidade, entidade_id),
    KEY idx_aud_data (criado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cofre: credenciais criptografadas com a chave mestra (fora do banco)
CREATE TABLE cofre (
    nome VARCHAR(80) PRIMARY KEY,
    valor_cripto TEXT NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE configuracoes (
    nome VARCHAR(80) PRIMARY KEY,
    valor VARCHAR(500) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO configuracoes (nome, valor) VALUES
('retencao_anos', '5'),
('whatsapp_provedor', 'waha'),
('whatsapp_confirmar', '1'),
('fiscal_ambiente', '2');
