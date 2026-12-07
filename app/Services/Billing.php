<?php

namespace App\Services;

use App\Controllers\UtilsController;
use App\Http\HttpException;
use App\Models\Db;

/**
 * Tipos de conta, planos e consumo. Veja docs/PLANOS-COBRANCA.md.
 *
 * - Conta vitalícia: emite sem limite e nunca é cobrada (o consumo é medido só para acompanhamento).
 * - Conta paga: mensalidade do plano + notas excedentes + CNPJs extras.
 *
 * Conta como uso: nota autorizada em produção (NF-e, NFC-e, NFS-e), mesmo que cancelada depois.
 * CNPJ ativo: CNPJ da conta que emitiu ao menos uma nota em produção no mês.
 * Nunca é bloqueado: homologação, cancelamento, carta de correção, consultas.
 */
final class Billing
{
  public const TYPE_LIFETIME = 'vitalicia';
  public const TYPE_PAID = 'paga';

  public const STATUS_ACTIVE = 'ativa';
  public const STATUS_OVERDUE = 'inadimplente';
  public const STATUS_SUSPENDED = 'suspensa';

  public const GRACE_DAYS = 7;
  public const DEFAULT_PLAN = 'inicial';
  public const WARNING_LEVELS = [100, 80];

  /* ------------------------------------------------------------------ */
  /* Regras puras (sem banco), cobertas por tests/billing.php             */
  /* ------------------------------------------------------------------ */

  /** Ciclo de cobrança = mês civil. */
  public static function period(?int $now = null): array
  {
    $now ??= time();
    $start = strtotime(date('Y-m-01 00:00:00', $now));
    $end = strtotime('+1 month', $start);

    return [
      'cycle' => date('Y-m', $start),
      'start' => date('Y-m-d H:i:s', $start),
      'end' => date('Y-m-d H:i:s', $end),
    ];
  }

  /** Status levando em conta a carência: inadimplente há mais de GRACE_DAYS vira suspensa. */
  public static function effectiveStatus(array $account, ?int $now = null): string
  {
    $now ??= time();
    $status = (string) ($account['status_cobranca'] ?? self::STATUS_ACTIVE);

    if ($status === self::STATUS_OVERDUE) {
      $since = !empty($account['inadimplente_desde']) ? strtotime((string) $account['inadimplente_desde']) : false;
      if ($since !== false && $now - $since > self::GRACE_DAYS * 86400) {
        return self::STATUS_SUSPENDED;
      }
    }

    return in_array($status, [self::STATUS_ACTIVE, self::STATUS_OVERDUE, self::STATUS_SUSPENDED], true)
      ? $status
      : self::STATUS_ACTIVE;
  }

  public static function isLifetime(array $account): bool
  {
    return ($account['tipo'] ?? self::TYPE_PAID) === self::TYPE_LIFETIME;
  }

  /** Motivo para recusar uma emissão em produção, ou null se pode emitir. */
  public static function blockReason(array $account, ?int $now = null): ?string
  {
    if (self::isLifetime($account)) {
      return null;
    }

    if (self::effectiveStatus($account, $now) === self::STATUS_SUSPENDED) {
      return 'Emissão em produção suspensa por pendência de pagamento. Regularize a cobrança para voltar a emitir. '
        . 'Homologação, consultas e cancelamentos continuam disponíveis.';
    }

    return null;
  }

  /** Valor estimado do ciclo para um plano e um consumo. */
  public static function estimate(array $plan, int $notes, int $activeCnpjs): array
  {
    $includedNotes = (int) $plan['notas_incluidas'];
    $includedCnpjs = (int) $plan['cnpjs_incluidos'];
    $overageNotes = max(0, $notes - $includedNotes);
    $extraCnpjs = max(0, $activeCnpjs - $includedCnpjs);
    $cnpjPrice = $plan['preco_cnpj_extra'] !== null ? (float) $plan['preco_cnpj_extra'] : null;

    $base = round((float) $plan['preco_mensal'], 2);
    $overage = round($overageNotes * (float) $plan['preco_nota_excedente'], 2);
    $cnpjs = $cnpjPrice !== null ? round($extraCnpjs * $cnpjPrice, 2) : 0.0;

    return [
      'base' => $base,
      'overage_notes' => $overageNotes,
      'overage_amount' => $overage,
      'extra_cnpjs' => $extraCnpjs,
      'extra_cnpjs_amount' => $cnpjs,
      // Plano sem CNPJ extra e acima do limite: precisa mudar de plano.
      'cnpj_limit_exceeded' => $cnpjPrice === null && $extraCnpjs > 0,
      'total' => round($base + $overage + $cnpjs, 2),
    ];
  }

  /** Maior nível de aviso (80 ou 100) atingido pelo consumo, ou null. */
  public static function warningLevel(int $notes, int $includedNotes): ?int
  {
    if ($includedNotes <= 0) {
      return null;
    }

    foreach (self::WARNING_LEVELS as $level) {
      if ($notes * 100 >= $includedNotes * $level) {
        return $level;
      }
    }

    return null;
  }

  /* ------------------------------------------------------------------ */
  /* Banco                                                               */
  /* ------------------------------------------------------------------ */

  public static function plans(bool $onlyActive = true): array
  {
    $rows = Db::all('SELECT * FROM planos' . ($onlyActive ? ' WHERE ativo = 1' : '') . ' ORDER BY ordem, id');

    return array_map([self::class, 'presentPlan'], $rows);
  }

  public static function planRow(?int $planId): ?array
  {
    if ($planId) {
      $plan = Db::one('SELECT * FROM planos WHERE id = ?', [$planId]);
      if ($plan) {
        return $plan;
      }
    }

    return Db::one('SELECT * FROM planos WHERE slug = ?', [self::DEFAULT_PLAN]);
  }

  public static function planBySlug(string $slug): ?array
  {
    return Db::one('SELECT * FROM planos WHERE slug = ?', [$slug]);
  }

  /** Consumo de produção da conta no ciclo. */
  public static function usage(int $accountId, ?array $period = null): array
  {
    $period ??= self::period();
    $rows = Db::all(
      "SELECT tipo, COUNT(*) AS total
         FROM emissoes
        WHERE conta_id = ? AND ambiente = 'production' AND status <> 'denegada' AND created_at >= ? AND created_at < ?
        GROUP BY tipo",
      [$accountId, $period['start'], $period['end']]
    );
    $cnpjs = Db::one(
      "SELECT COUNT(DISTINCT empresa) AS total
         FROM emissoes
        WHERE conta_id = ? AND ambiente = 'production' AND status <> 'denegada' AND created_at >= ? AND created_at < ?",
      [$accountId, $period['start'], $period['end']]
    );

    $byType = ['NFE' => 0, 'NFCE' => 0, 'NFSE' => 0];
    $notes = 0;
    foreach ($rows as $row) {
      $type = strtoupper((string) $row['tipo']);
      $byType[$type] = ($byType[$type] ?? 0) + (int) $row['total'];
      $notes += (int) $row['total'];
    }

    return ['notes' => $notes, 'by_type' => $byType, 'active_cnpjs' => (int) ($cnpjs['total'] ?? 0)];
  }

  /** Resumo do plano e do consumo para o painel e para o admin. */
  public static function summary(array $account, ?int $now = null): array
  {
    $period = self::period($now);
    $usage = self::usage((int) $account['id'], $period);
    $lifetime = self::isLifetime($account);
    $plan = $lifetime ? null : self::planRow(isset($account['plano_id']) ? (int) $account['plano_id'] : null);

    return [
      'type' => $lifetime ? self::TYPE_LIFETIME : self::TYPE_PAID,
      'status' => $lifetime ? self::STATUS_ACTIVE : self::effectiveStatus($account, $now),
      'overdue_since' => $lifetime ? null : self::iso($account['inadimplente_desde'] ?? null),
      'grace_days' => self::GRACE_DAYS,
      'period' => [
        'cycle' => $period['cycle'],
        'start' => self::iso($period['start']),
        'end' => self::iso($period['end']),
      ],
      'plan' => $plan ? self::presentPlan($plan) : null,
      'usage' => $usage,
      'estimate' => $plan ? self::estimate($plan, $usage['notes'], $usage['active_cnpjs']) : null,
    ];
  }

  /**
   * Antes de emitir: recusa com 402 se a dona da empresa estiver suspensa e a nota for de produção.
   * Empresas sem conta (legado) e homologação nunca são bloqueadas.
   */
  public static function assertCanEmit(string $cnpj): void
  {
    $cnpj = UtilsController::soNumero($cnpj);
    if ($cnpj === '') {
      return; // o controller devolve o erro de payload.
    }

    $owner = EmissionTracker::ownership($cnpj);
    if ($owner['ambiente'] !== 'production' || $owner['conta_id'] === null) {
      return;
    }

    $account = Db::one('SELECT id, tipo, status_cobranca, inadimplente_desde FROM contas WHERE id = ?', [$owner['conta_id']]);
    $reason = $account ? self::blockReason($account) : null;
    if ($reason !== null) {
      throw new HttpException($reason, 402, ['code' => 'BILLING_SUSPENDED']);
    }
  }

  /** Depois de uma autorização: avisa por e-mail ao atingir 80% e 100% da franquia. Nunca lança exceção. */
  public static function afterAuthorized(?int $accountId, string $environment): void
  {
    if ($accountId === null || $environment !== 'production') {
      return;
    }

    try {
      $account = Db::one('SELECT * FROM contas WHERE id = ?', [$accountId]);
      if (!$account || self::isLifetime($account)) {
        return;
      }

      $plan = self::planRow($account['plano_id'] !== null ? (int) $account['plano_id'] : null);
      if (!$plan) {
        return;
      }

      $period = self::period();
      $usage = self::usage($accountId, $period);
      $level = self::warningLevel($usage['notes'], (int) $plan['notas_incluidas']);
      if ($level === null) {
        return;
      }

      $alreadySent = $account['aviso_uso_ciclo'] === $period['cycle'] ? (int) $account['aviso_uso_nivel'] : 0;
      if ($level <= $alreadySent) {
        return;
      }

      // Grava antes de enviar: em requisições simultâneas, só uma ganha o UPDATE.
      $claimed = Db::run(
        'UPDATE contas SET aviso_uso_ciclo = ?, aviso_uso_nivel = ?
          WHERE id = ? AND (aviso_uso_ciclo IS NULL OR aviso_uso_ciclo <> ? OR aviso_uso_nivel < ?)',
        [$period['cycle'], $level, $accountId, $period['cycle'], $level]
      );
      if ($claimed === 0) {
        return;
      }

      $included = (int) $plan['notas_incluidas'];
      $price = number_format((float) $plan['preco_nota_excedente'], 2, ',', '.');
      $body = $level >= 100
        ? "Olá, {$account['nome']}.\n\nVocê usou todas as {$included} notas do plano {$plan['nome']} neste mês. "
          . "As emissões continuam normalmente, e cada nota excedente custa R$ {$price}.\n\n"
          . "Se o volume vai continuar alto, um plano maior pode sair mais barato. Veja o consumo em Plano e uso, no painel."
        : "Olá, {$account['nome']}.\n\nVocê já usou {$usage['notes']} das {$included} notas do plano {$plan['nome']} neste mês (80%). "
          . "Depois da franquia, as emissões continuam e cada nota excedente custa R$ {$price}.\n\n"
          . "Acompanhe o consumo em Plano e uso, no painel.";

      Mailer::send(
        $account['email'],
        $level >= 100 ? 'Franquia do mês atingida — MuiraSoft Emissor' : 'Você usou 80% da franquia — MuiraSoft Emissor',
        $body
      );
    } catch (\Throwable $exception) {
      error_log('[Billing::afterAuthorized] ' . $exception->getMessage());
    }
  }

  public static function presentPlan(array $plan): array
  {
    return [
      'id' => (int) $plan['id'],
      'slug' => $plan['slug'],
      'name' => $plan['nome'],
      'monthly_price' => (float) $plan['preco_mensal'],
      'included_cnpjs' => (int) $plan['cnpjs_incluidos'],
      'included_notes' => (int) $plan['notas_incluidas'],
      'overage_note_price' => (float) $plan['preco_nota_excedente'],
      'extra_cnpj_price' => $plan['preco_cnpj_extra'] !== null ? (float) $plan['preco_cnpj_extra'] : null,
      'active' => (bool) ($plan['ativo'] ?? true),
    ];
  }

  private static function iso(?string $datetime): ?string
  {
    return $datetime ? date(DATE_ATOM, strtotime($datetime)) : null;
  }
}
