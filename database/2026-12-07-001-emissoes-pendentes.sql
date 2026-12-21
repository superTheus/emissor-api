-- Emissões gravadas antes do envio à SEFAZ — 07/12/2026
-- Idempotente (MariaDB 10.3+). Veja docs/MELHORIAS-LEGADO.md, seção "Emissão de NF-e e NFC-e — 07/12/2026".
--
-- Cada NF-e/NFC-e assinada é gravada aqui antes de ir para a SEFAZ e sai daqui
-- quando o resultado é conhecido. O que sobra é:
--   transmitindo  situação desconhecida (timeout, queda): conferida pela chave antes da próxima emissão
--   contingencia  NFC-e emitida offline (tpEmis 9), aguardando transmissão pelo worker
--   rejeitada     NFC-e de contingência rejeitada na transmissão: precisa de correção
--   inutilizar    número que não chegou à SEFAZ e ficou para trás: precisa de inutilização

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS emissoes_pendentes (
  chave CHAR(44) NOT NULL,
  empresa VARCHAR(14) NOT NULL,
  tipo VARCHAR(10) NOT NULL,
  modelo TINYINT NOT NULL,
  ambiente TINYINT NOT NULL,
  serie INT NOT NULL,
  numero INT NOT NULL,
  tp_emis TINYINT NOT NULL DEFAULT 1,
  status VARCHAR(20) NOT NULL DEFAULT 'transmitindo',
  xml LONGTEXT NOT NULL,
  motivo VARCHAR(500) NULL,
  tentativas INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (chave),
  UNIQUE KEY uk_pendentes_numero (empresa, modelo, ambiente, serie, numero),
  KEY idx_pendentes_status (status, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
