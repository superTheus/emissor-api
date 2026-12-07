<?php

namespace App\Controllers;

use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Models\AccountModel;
use App\Models\Db;
use App\Services\Billing;

/**
 * Rotas internas (ADMIN_API_TOKEN): tipo de conta, plano e status de cobrança.
 * Só o admin marca uma conta como vitalícia; o cliente não tem rota para isso.
 */
final class AdminController
{
  private const LIST_LIMIT = 200;

  public function plans(): void
  {
    JsonResponse::send(Billing::plans(false));
  }

  public function accounts(array $query): void
  {
    $search = trim((string) ($query['q'] ?? ''));
    $params = [];
    $where = '';
    if ($search !== '') {
      $where = 'WHERE email LIKE ? OR nome LIKE ? OR empresa LIKE ? OR documento = ?';
      $like = '%' . $search . '%';
      $params = [$like, $like, $like, preg_replace('/\D/', '', $search)];
    }

    $rows = Db::all("SELECT * FROM contas {$where} ORDER BY id DESC LIMIT " . self::LIST_LIMIT, $params);
    JsonResponse::send(array_map(static fn(array $row) => self::present($row), $rows));
  }

  public function account(string $id): void
  {
    JsonResponse::send(self::present($this->find($id)));
  }

  /** {type?: vitalicia|paga, plan?: slug, status?: ativa|inadimplente|suspensa} */
  public function updateBilling(string $id, array $data): void
  {
    $account = $this->find($id);
    $sets = [];
    $params = [];
    $errors = [];

    if (array_key_exists('type', $data)) {
      if (!in_array($data['type'], [Billing::TYPE_LIFETIME, Billing::TYPE_PAID], true)) {
        $errors['type'] = 'Use vitalicia ou paga.';
      } else {
        $sets[] = 'tipo = ?';
        $params[] = $data['type'];
      }
    }

    if (array_key_exists('plan', $data)) {
      $plan = is_string($data['plan']) ? Billing::planBySlug($data['plan']) : null;
      if (!$plan) {
        $errors['plan'] = 'Plano não encontrado.';
      } else {
        $sets[] = 'plano_id = ?';
        $params[] = (int) $plan['id'];
      }
    }

    if (array_key_exists('status', $data)) {
      $status = $data['status'];
      if (!in_array($status, [Billing::STATUS_ACTIVE, Billing::STATUS_OVERDUE, Billing::STATUS_SUSPENDED], true)) {
        $errors['status'] = 'Use ativa, inadimplente ou suspensa.';
      } else {
        $sets[] = 'status_cobranca = ?';
        $params[] = $status;
        if ($status === Billing::STATUS_ACTIVE) {
          $sets[] = 'inadimplente_desde = NULL';
        } elseif ($account['status_cobranca'] === Billing::STATUS_ACTIVE || empty($account['inadimplente_desde'])) {
          // A carência conta a partir da primeira vez que a conta saiu de "ativa".
          $sets[] = 'inadimplente_desde = ?';
          $params[] = Db::now();
        }
      }
    }

    if ($errors) {
      throw new HttpException('Dados inválidos.', 422, ['fields' => $errors]);
    }
    if (!$sets) {
      throw new HttpException('Informe type, plan ou status.', 422);
    }

    $params[] = (int) $account['id'];
    Db::run('UPDATE contas SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);

    JsonResponse::send(self::present($this->find($id)));
  }

  private function find(string $id): array
  {
    $account = ctype_digit($id) ? (new AccountModel())->findById((int) $id) : null;
    if (!$account) {
      throw new HttpException('Conta não encontrada.', 404);
    }

    return $account;
  }

  private static function present(array $account): array
  {
    return AccountModel::present($account) + ['billing' => Billing::summary($account)];
  }
}
