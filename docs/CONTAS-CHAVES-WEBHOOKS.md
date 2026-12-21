# Contas, chaves de API e webhooks — 04/12/2026

> Planos, tipos de conta e cobrança: veja `PLANOS-COBRANCA.md`.

Este documento descreve a camada comercial do emissor: contas de clientes, sessão do painel, chaves de API, escopo dos dados por conta e webhooks. Ele prevalece sobre os trechos de `DOCUMENTACAO-HUMANA.md` e `MELHORIAS-LEGADO.md` que dizem que o emissor não tem autenticação.

## 1. Instalação

1. Faça backup do banco.
2. Rode a migração (idempotente, MariaDB 10.3+):

   ```bash
   mysql emissor < database/2026-12-03-001-contas-chaves-webhooks.sql
   ```

   Ela cria `contas`, `contas_sessoes`, `contas_senha_resets`, `api_chaves`, `webhooks`, `webhook_entregas` e `emissoes_rejeicoes`. Também acrescenta `empresa.conta_id`, `empresa.logo` e as colunas `conta_id`, `ambiente`, `status`, `valor`, `destinatario` e `created_at` em `emissoes`. As emissões antigas recebem o ambiente atual da empresa, e as que têm evento de cancelamento ficam com status `cancelada`.

   Depois rode `database/2026-12-21-001-chave-api-global.sql`, que tira o ambiente das chaves de API (seção 2).

3. Configure o `.env` (veja `.env.example`):

   | Variável | Uso |
   |---|---|
   | `API_AUTH_MODE` | `required` (padrão): `/company/*` e `/fiscal/*` exigem credencial. `optional`: sem credencial continua funcionando como antes, para migrar clientes legados aos poucos. |
   | `ADMIN_API_TOKEN` | Token interno com acesso a todas as empresas, inclusive às sem conta. Use um valor longo e aleatório. Vazio desativa. |
   | `APP_ENV` | `development` libera URLs `http://` e de rede local nos webhooks. Em produção, só `https://` público. |
   | `FRONT_URL` | Endereço do painel, usado no link de redefinição de senha (`FRONT_URL/redefinir-senha?token=...`). |
   | `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `MAIL_REPLY_TO`, `MAIL_TIMEOUT` | Envio por SMTP (PHPMailer). Sem `MAIL_HOST`, ou com `MAIL_ENABLED=false`, o conteúdo vai para o log de erros. |

4. Agende o worker de webhooks a cada minuto:

   ```cron
   * * * * * php /caminho/back/scripts/webhooks-worker.php >> /var/log/emissor-webhooks.log 2>&1
   ```

5. Vincule as empresas legadas às contas (seção 6).

O `.htaccess` repassa o cabeçalho `Authorization` ao PHP. Em nginx/php-fpm, ele já chega em `HTTP_AUTHORIZATION`.

## 2. Credenciais

| Tipo | Formato | Onde vale | Guardado como |
|---|---|---|---|
| Sessão do painel | 64 hex | rotas do painel e rotas fiscais | SHA-256; expira 30 dias após o último uso |
| Chave de API | `ms_key_` + 40 caracteres (antigas: `ms_test_`/`ms_live_`) | só `/company/*` e `/fiscal/*` | SHA-256 + 4 últimos caracteres |
| Token admin | `ADMIN_API_TOKEN` | `/company/*` e `/fiscal/*`, sem escopo | só no `.env` |

Todas vão em `Authorization: Bearer <credencial>`.

- A chave define só a **conta** e vale para todas as empresas dela. Quem decide homologação (`tpAmb=2`) ou produção (`tpAmb=1`) é o `tpamb` cadastrado em cada empresa: a mesma chave emite em produção para uma empresa e em homologação para outra. Para levar uma empresa à produção, basta mudar o `tpamb` dela. Desde 21/12/2026 (antes o prefixo `ms_test_`/`ms_live_` forçava o ambiente). As chaves antigas continuam valendo e seguem a regra nova.
- Com chave de API, as consultas de emissões (`/fiscal/emissoes`, eventos) trazem os dois ambientes; cada emissão informa o seu em `ambiente`.
- Com sessão ou token admin, o cabeçalho `X-Environment: sandbox|production` (padrão `sandbox`) escolhe o ambiente **exibido** no painel: emissões, rejeições e webhooks. Ele nunca altera o ambiente da emissão, que é sempre o `tpamb` da empresa.
- Login: depois de 5 senhas erradas, a conta fica bloqueada por 15 minutos.
- Limites: 10 chaves ativas por conta e 10 webhooks por ambiente.

## 3. Escopo dos dados

`App\Auth\AuthContext` guarda quem fez a requisição. Quando ela vem de uma conta (sessão ou chave), os Models filtram sozinhos:

- `CompanyModel`: só empresas com `conta_id` da conta. A criação grava o `conta_id`.
- `EmissoesModel`: `conta_id` sempre; `ambiente` só no painel (seletor de ambiente). Com chave de API, os dois ambientes.
- `EmissoesEventosModel`: só eventos de emissões da conta.

O CNPJ é único na plataforma: uma empresa não pode ser cadastrada por duas contas.

Empresas e emissões com `conta_id` nulo são legadas. Ficam visíveis apenas para o token admin ou sem credencial no modo `optional`.

## 4. Rotas novas

| Método | Rota | Credencial | Descrição |
|---|---|---|---|
| POST | `/auth/register` | — | `{name, email, password, company, document}` → `{token, user}` |
| POST | `/auth/login` | — | `{email, password}` → `{token, user}` |
| GET | `/auth/me` | sessão | usuário logado |
| POST | `/auth/logout` | sessão | encerra a sessão |
| POST | `/auth/forgot-password` | — | envia o link (resposta igual exista ou não a conta) |
| POST | `/auth/reset-password` | — | `{token, password}`; encerra todas as sessões |
| PUT | `/account` | sessão | `{name, company, document, phone}` |
| PUT | `/account/password` | sessão | `{current, password}` |
| GET/POST | `/api-keys` | sessão | lista / cria (`secret` só na criação) |
| DELETE | `/api-keys/{id}` | sessão | revoga |
| GET/POST | `/webhooks` | sessão | lista / cria |
| PUT/DELETE | `/webhooks/{id}` | sessão | atualiza / remove |
| GET | `/webhooks/{id}/deliveries` | sessão | últimas 50 entregas |
| POST | `/webhooks/{id}/test` | sessão | envia o evento `TESTE` na hora |
| GET | `/panel/emissions?days=90` | sessão | emissões e rejeições do ambiente, sem XML/PDF (até 366 dias) |

Erros de validação: `422` com `{error, fields: {campo: mensagem}}`. Sem credencial ou com credencial inválida: `401` com `{error}`.

As tabelas auxiliares (NCM, CFOP, CEST, IBPT, estados, municípios etc.) continuam públicas.

## 5. Webhooks

Eventos: `NFE_AUTORIZADA`, `NFE_REJEITADA`, `NFE_CANCELADA`, `NFE_CARTA_CORRECAO`, `NFCE_AUTORIZADA`, `NFCE_REJEITADA`, `NFCE_CANCELADA`, `NFSE_AUTORIZADA`, `NFSE_CANCELADA` (lista em `App\Services\WebhookEvents`).

Onde são gerados:

- `EmissoesModel::create()` → `*_AUTORIZADA`, que também grava `valor`, `destinatario` e `created_at` lidos do XML.
- `EmissoesEventosModel::create()` → `*_CANCELADA` (e status `cancelada`) ou `NFE_CARTA_CORRECAO`.
- `HandlesSefazAuthorizationResponse::registrarRejeicao()` → `*_REJEITADA` e uma linha em `emissoes_rejeicoes` (NF-e e NFC-e).

Entrega:

- `POST` JSON `{id, event, dateCreated, environment, data}` com os cabeçalhos `muirasoft-access-token` (quando configurado), `X-MuiraSoft-Event` e `X-MuiraSoft-Event-Id`.
- Sucesso é qualquer `2xx` em até 10 s. Redirecionamentos não são seguidos.
- O envio acontece no fim da própria requisição, depois de `fastcgi_finish_request()`, e o cliente da API não espera por ele. As falhas ficam `pending` com `proxima_tentativa_em`, e o worker as reenvia (1 min, 5 min, 15 min, 30 min, 1 h, 2 h, 4 h, 8 h, 12 h). Na 10ª falha a entrega vira `failed`.
- Envio `SEQUENTIAL`: uma entrega só sai depois que as anteriores do mesmo webhook foram entregues. `NON_SEQUENTIAL`: sem ordem.
- Depois de 15 falhas seguidas, o webhook fica `interrompido` e o e-mail cadastrado recebe um aviso. Reativá-lo no painel zera o contador e retoma a fila.
- Proteção contra SSRF (`App\Services\WebhookUrl`): só `https://` e só IPs públicos, a menos que `APP_ENV=development`.
- Cada entrega é reservada antes do envio, para que o worker e o envio no fim da requisição não mandem a mesma duas vezes.

## 6. Migrar empresas legadas

```bash
php scripts/assign-companies.php --list
php scripts/assign-companies.php cliente@empresa.com.br 12345678000199 --dry-run
php scripts/assign-companies.php cliente@empresa.com.br 12345678000199 98765432000188
php scripts/assign-companies.php cliente@empresa.com.br --all
```

O script vincula as empresas sem dono à conta, passa o `conta_id` para as emissões e rejeições delas e completa `valor`, `destinatario` e `created_at` a partir do XML. Empresas que já têm dono são ignoradas.

Sugestão de transição:

1. Deixe `API_AUTH_MODE=optional`.
2. Crie a conta de cada cliente e vincule as empresas dele.
3. Entregue as chaves de API.
4. Quando todos estiverem enviando chave, mude para `required`.

## 7. Testes

```bash
php scripts/lint.php
php tests/run.php
php tests/public-access.php
php tests/api-auth.php   # rotas protegidas com API_AUTH_MODE=required, sem banco
```

## 8. Limitações conhecidas

- Rejeições de NFS-e não são registradas, porque o fluxo da NFS-e não passa pelo trait de autorização da SEFAZ.
- Os eventos de certificado vencendo ou vencido ainda não existem.
- A data de emissões antigas só aparece no painel depois de rodar `assign-companies.php`, que lê o XML.
- `/fiscal/emissoes` (API pública) continua devolvendo XML e PDF em Base64. O painel usa `/panel/emissions`, que é mais leve.
