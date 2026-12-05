-- Contas de clientes, sessões do painel, chaves de API, webhooks e histórico do painel.
-- Idempotente: pode ser executada mais de uma vez (MariaDB 10.3+).

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS contas (
  id INT NOT NULL AUTO_INCREMENT,
  nome VARCHAR(150) NOT NULL,
  email VARCHAR(190) NOT NULL,
  senha_hash VARCHAR(255) NOT NULL,
  empresa VARCHAR(200) NULL,
  documento VARCHAR(20) NULL,
  telefone VARCHAR(20) NULL,
  falhas_login INT NOT NULL DEFAULT 0,
  bloqueado_ate DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_contas_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS contas_sessoes (
  id INT NOT NULL AUTO_INCREMENT,
  conta_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_sessoes_token (token_hash),
  KEY idx_sessoes_conta (conta_id),
  CONSTRAINT fk_sessoes_conta FOREIGN KEY (conta_id) REFERENCES contas (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS contas_senha_resets (
  id INT NOT NULL AUTO_INCREMENT,
  conta_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_resets_token (token_hash),
  CONSTRAINT fk_resets_conta FOREIGN KEY (conta_id) REFERENCES contas (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS api_chaves (
  id INT NOT NULL AUTO_INCREMENT,
  conta_id INT NOT NULL,
  ambiente ENUM('sandbox', 'production') NOT NULL,
  nome VARCHAR(80) NOT NULL,
  prefixo VARCHAR(10) NOT NULL,
  ultimos4 CHAR(4) NOT NULL,
  hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  expires_at DATETIME NULL,
  revoked_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_api_chaves_hash (hash),
  KEY idx_api_chaves_conta (conta_id, ambiente),
  CONSTRAINT fk_api_chaves_conta FOREIGN KEY (conta_id) REFERENCES contas (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS webhooks (
  id INT NOT NULL AUTO_INCREMENT,
  conta_id INT NOT NULL,
  ambiente ENUM('sandbox', 'production') NOT NULL,
  nome VARCHAR(80) NOT NULL,
  url VARCHAR(500) NOT NULL,
  email VARCHAR(190) NULL,
  eventos TEXT NOT NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  interrompido TINYINT(1) NOT NULL DEFAULT 0,
  tipo_envio ENUM('SEQUENTIAL', 'NON_SEQUENTIAL') NOT NULL DEFAULT 'SEQUENTIAL',
  auth_token VARCHAR(255) NULL,
  falhas_consecutivas INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_webhooks_conta (conta_id, ambiente),
  CONSTRAINT fk_webhooks_conta FOREIGN KEY (conta_id) REFERENCES contas (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- status: pending (aguardando envio/reenvio), success, failed (desistiu após o máximo de tentativas)
CREATE TABLE IF NOT EXISTS webhook_entregas (
  id INT NOT NULL AUTO_INCREMENT,
  webhook_id INT NOT NULL,
  evento_id VARCHAR(40) NOT NULL,
  evento VARCHAR(50) NOT NULL,
  payload LONGTEXT NOT NULL,
  status ENUM('pending', 'success', 'failed') NOT NULL DEFAULT 'pending',
  http_status INT NULL,
  duracao_ms INT NULL,
  tentativas INT NOT NULL DEFAULT 0,
  resposta TEXT NULL,
  proxima_tentativa_em DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_entregas_webhook (webhook_id, status, id),
  KEY idx_entregas_fila (status, proxima_tentativa_em),
  CONSTRAINT fk_entregas_webhook FOREIGN KEY (webhook_id) REFERENCES webhooks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Rejeições da SEFAZ, para o painel e para webhooks (não ocupam a tabela emissoes).
CREATE TABLE IF NOT EXISTS emissoes_rejeicoes (
  id INT NOT NULL AUTO_INCREMENT,
  conta_id INT NULL,
  ambiente ENUM('sandbox', 'production') NULL,
  tipo VARCHAR(10) NOT NULL,
  empresa VARCHAR(50) NOT NULL,
  numero INT NULL,
  serie INT NULL,
  cstat INT NULL,
  motivo TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_rejeicoes_conta (conta_id, ambiente, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dono da empresa. NULL = cadastro legado, acessível apenas por ADMIN_API_TOKEN ou modo opcional.
ALTER TABLE empresa ADD COLUMN IF NOT EXISTS conta_id INT NULL AFTER id;
ALTER TABLE empresa ADD COLUMN IF NOT EXISTS logo VARCHAR(255) NULL AFTER atividade;
ALTER TABLE empresa ADD INDEX IF NOT EXISTS idx_empresa_conta (conta_id);

-- Metadados das emissões usados no painel e nos webhooks.
ALTER TABLE emissoes ADD COLUMN IF NOT EXISTS conta_id INT NULL;
ALTER TABLE emissoes ADD COLUMN IF NOT EXISTS ambiente ENUM('sandbox', 'production') NULL;
ALTER TABLE emissoes ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'autorizada';
ALTER TABLE emissoes ADD COLUMN IF NOT EXISTS valor DECIMAL(15, 2) NULL;
ALTER TABLE emissoes ADD COLUMN IF NOT EXISTS destinatario VARCHAR(200) NULL;
ALTER TABLE emissoes ADD COLUMN IF NOT EXISTS created_at DATETIME NULL;
ALTER TABLE emissoes ADD INDEX IF NOT EXISTS idx_emissoes_conta (conta_id, ambiente, created_at);

-- Preenche o ambiente das emissões antigas a partir do ambiente atual da empresa.
UPDATE emissoes e
  JOIN empresa c ON c.cnpj = e.empresa
   SET e.ambiente = IF(c.tpamb = 1, 'production', 'sandbox')
 WHERE e.ambiente IS NULL;

-- Emissões canceladas antes desta migração.
UPDATE emissoes e
   SET e.status = 'cancelada'
 WHERE EXISTS (SELECT 1 FROM emissoes_eventos ev WHERE ev.chave = e.chave AND ev.tipo = 'CANCELAMENTO');
