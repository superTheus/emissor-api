-- Tipos de conta (vitalícia / paga), planos e status de cobrança — 06/12/2026
-- Idempotente (MariaDB 10.3+). Veja docs/PLANOS-COBRANCA.md.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS planos (
  id INT NOT NULL AUTO_INCREMENT,
  slug VARCHAR(40) NOT NULL,
  nome VARCHAR(80) NOT NULL,
  preco_mensal DECIMAL(10, 2) NOT NULL,
  cnpjs_incluidos INT NOT NULL,
  notas_incluidas INT NOT NULL,
  preco_nota_excedente DECIMAL(10, 4) NOT NULL,
  -- NULL: o plano não aceita CNPJ extra (o cliente precisa mudar de plano).
  preco_cnpj_extra DECIMAL(10, 2) NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  ordem INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_planos_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Valores iniciais. Para mudar preços depois, faça UPDATE em planos (não rode este INSERT de novo).
INSERT IGNORE INTO planos (slug, nome, preco_mensal, cnpjs_incluidos, notas_incluidas, preco_nota_excedente, preco_cnpj_extra, ordem) VALUES
  ('inicial',      'Inicial',       49.00,  1,   300, 0.1500, NULL,  1),
  ('profissional', 'Profissional', 149.00,  5,  2000, 0.1000, 15.00, 2),
  ('escala',       'Escala',       399.00, 30, 10000, 0.0600,  9.00, 3);

-- vitalicia: emite sem limite e nunca é cobrada. paga: segue o plano.
ALTER TABLE contas ADD COLUMN IF NOT EXISTS tipo ENUM('vitalicia', 'paga') NOT NULL DEFAULT 'paga' AFTER telefone;
ALTER TABLE contas ADD COLUMN IF NOT EXISTS plano_id INT NULL AFTER tipo;
-- ativa: normal. inadimplente: aviso, ainda emite (carência). suspensa: produção bloqueada.
ALTER TABLE contas ADD COLUMN IF NOT EXISTS status_cobranca ENUM('ativa', 'inadimplente', 'suspensa') NOT NULL DEFAULT 'ativa' AFTER plano_id;
ALTER TABLE contas ADD COLUMN IF NOT EXISTS inadimplente_desde DATETIME NULL AFTER status_cobranca;
-- Último aviso de consumo enviado (ciclo AAAA-MM e nível 80/100), para não repetir e-mails.
ALTER TABLE contas ADD COLUMN IF NOT EXISTS aviso_uso_ciclo CHAR(7) NULL AFTER inadimplente_desde;
ALTER TABLE contas ADD COLUMN IF NOT EXISTS aviso_uso_nivel TINYINT NULL AFTER aviso_uso_ciclo;
ALTER TABLE contas ADD INDEX IF NOT EXISTS idx_contas_plano (plano_id);

-- Contas existentes sem plano entram no Inicial.
UPDATE contas SET plano_id = (SELECT id FROM planos WHERE slug = 'inicial') WHERE plano_id IS NULL;

-- Consulta de consumo do mês: emissões de produção por conta e data.
ALTER TABLE emissoes ADD INDEX IF NOT EXISTS idx_emissoes_uso (conta_id, ambiente, created_at, empresa);
