-- Chave de API global por conta — 21/12/2026
-- Idempotente (MariaDB 10.3+). Veja docs/CONTAS-CHAVES-WEBHOOKS.md.
--
-- A chave deixa de pertencer a um ambiente: ela vale para todas as empresas da conta,
-- e o ambiente da SEFAZ (homologação ou produção) vem do tpamb cadastrado em cada empresa.
-- Chaves antigas (ms_test_ / ms_live_) continuam válidas e passam a seguir a mesma regra.

SET NAMES utf8mb4;

-- O índice (conta_id, ambiente) dá lugar a um só de conta_id. O novo é criado antes de
-- remover o antigo porque a FK da conta precisa de um índice em conta_id o tempo todo.
ALTER TABLE api_chaves ADD INDEX IF NOT EXISTS idx_api_chaves_conta_id (conta_id);
ALTER TABLE api_chaves DROP INDEX IF EXISTS idx_api_chaves_conta;
ALTER TABLE api_chaves DROP COLUMN IF EXISTS ambiente;
