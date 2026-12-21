# Planos, tipos de conta e cobrança — 06/12/2026

Fase 1 da cobrança: tipos de conta, planos, medição de consumo e bloqueio por inadimplência. **Ainda não há gateway**: a cobrança é feita por fora, e o status de pagamento é atualizado pelas rotas admin.

## 1. Instalação

```bash
mysql emissor < database/2026-12-06-001-planos-cobranca.sql
```

A migração é idempotente. Ela cria `planos` com os três planos iniciais, adiciona em `contas` as colunas `tipo`, `plano_id`, `status_cobranca`, `inadimplente_desde`, `aviso_uso_ciclo` e `aviso_uso_nivel`, e coloca as contas existentes no plano **Inicial**. Novas contas também nascem como `paga` no Inicial.

Precisa de `ADMIN_API_TOKEN` no `.env` para usar as rotas admin.

## 2. Tipos de conta

| Tipo | Regra |
|---|---|
| `vitalicia` | Emite sem limite e nunca é cobrada. O consumo continua medido, só para acompanhamento. Só o admin define. |
| `paga` | Mensalidade do plano + notas excedentes + CNPJs extras. |

## 3. Planos (tabela `planos`)

| slug | Mensalidade | CNPJs | Notas/mês | Nota excedente | CNPJ extra |
|---|---|---|---|---|---|
| `inicial` | R$ 49 | 1 | 300 | R$ 0,15 | não aceita |
| `profissional` | R$ 149 | 5 | 2.000 | R$ 0,10 | R$ 15 |
| `escala` | R$ 399 | 30 | 10.000 | R$ 0,06 | R$ 9 |

Para mudar preços: `UPDATE planos SET ... WHERE slug = '...'`. Para retirar um plano da vitrine: `ativo = 0` (contas que já estão nele continuam).

## 4. O que conta

- **Uso:** nota autorizada em **produção** (NF-e, NFC-e, NFS-e) no mês civil, mesmo que cancelada depois.
- **CNPJ ativo:** CNPJ da conta que emitiu ao menos uma nota em produção no mês. Empresa cadastrada e parada não conta.
- **Nunca conta:** homologação, rejeições, cancelamento, CC-e, inutilização, consultas.
- **Ciclo:** mês civil (dia 1 a último dia).

Não há limite rígido de volume: passou da franquia, vira excedente. A conta recebe e-mail ao atingir 80% e 100% da franquia (uma vez por nível por mês).

## 5. Inadimplência

| `status_cobranca` | Efeito |
|---|---|
| `ativa` | Normal. |
| `inadimplente` | Aviso no painel. Emite normalmente por **7 dias** a partir de `inadimplente_desde`. Depois disso, passa a valer como `suspensa` automaticamente (sem cron). |
| `suspensa` | `POST /fiscal/nfe`, `/fiscal/nfce` e `/fiscal/nfse` em produção respondem **402** com `code: BILLING_SUSPENDED`. |

Mesmo suspensa, a conta continua com homologação, preview, consultas, **cancelamento** e CC-e (o cancelamento tem prazo legal). Contas vitalícias e empresas sem conta (legado) nunca são bloqueadas.

O bloqueio olha a conta **dona da empresa** (`empresa.conta_id`), então vale também para emissões feitas com o token admin.

## 6. Rotas

| Método | Rota | Credencial | Descrição |
|---|---|---|---|
| GET | `/account/billing` | sessão | tipo, status, plano, consumo do mês, estimativa e lista de planos |
| GET | `/admin/plans` | admin | todos os planos, inclusive inativos |
| GET | `/admin/accounts?q=` | admin | contas (até 200) com resumo de cobrança; `q` busca por e-mail, nome, empresa ou documento |
| GET | `/admin/accounts/{id}` | admin | uma conta com resumo de cobrança |
| PUT | `/admin/accounts/{id}/billing` | admin | `{type?, plan?, status?}` |

Exemplos:

```bash
# Tornar uma conta vitalícia
curl -X PUT "$API/admin/accounts/12/billing" -H "Authorization: Bearer $ADMIN_API_TOKEN" \
  -H "Content-Type: application/json" -d '{"type":"vitalicia"}'

# Mudar de plano
curl -X PUT "$API/admin/accounts/12/billing" -H "Authorization: Bearer $ADMIN_API_TOKEN" \
  -H "Content-Type: application/json" -d '{"plan":"profissional"}'

# Marcar pagamento pendente (inicia a carência) e, depois, regularizar
curl -X PUT "$API/admin/accounts/12/billing" -H "Authorization: Bearer $ADMIN_API_TOKEN" \
  -H "Content-Type: application/json" -d '{"status":"inadimplente"}'
curl -X PUT "$API/admin/accounts/12/billing" -H "Authorization: Bearer $ADMIN_API_TOKEN" \
  -H "Content-Type: application/json" -d '{"status":"ativa"}'
```

Sem acesso por HTTP, o mesmo pode ser feito por SQL:

```sql
UPDATE contas SET tipo = 'vitalicia' WHERE email = 'cliente@exemplo.com.br';
```

## 7. Código

- `app/Services/Billing.php`: regras (estimativa, carência, bloqueio, avisos) e consultas de consumo.
- `app/Controllers/AdminController.php`: rotas admin.
- `app/Routers/Routers.php`: middleware que chama `Billing::assertCanEmit()` antes das emissões.
- `app/Models/EmissoesModel.php`: chama `Billing::afterAuthorized()` depois de gravar a nota (avisos de 80%/100%).
- `tests/billing.php`: testes das regras, sem banco.
- Painel: `front/src/views/app/BillingView.vue` (rota `/painel/plano`) e o card da barra lateral.

## 8. Fase 2 (pendente)

Gateway de pagamento (Asaas recomendado), faturas, cobrança automática no fechamento do ciclo, webhooks de pagamento atualizando `status_cobranca` e troca de plano pelo próprio cliente.
