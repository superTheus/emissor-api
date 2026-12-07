<?php

namespace App\Controllers;

use App\Auth\AuthContext;
use App\Auth\Authenticator;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Validator;
use App\Models\AccountModel;
use App\Models\SessionModel;
use App\Services\Billing;

final class AccountController
{
  public function update(array $data): void
  {
    $v = new Validator($data);
    $name = $v->string('name', 3, 150, 'Informe seu nome completo.');
    $company = $v->optionalString('company', 200);
    $document = $v->digits('document', [11, 14]);
    $phone = $v->digits('phone', [10, 11]);
    $v->validate();

    $account = (new AccountModel())->updateProfile(AuthContext::accountId(), compact('name', 'company', 'document', 'phone'));
    JsonResponse::send(AccountModel::present($account));
  }

  public function changePassword(array $data): void
  {
    $v = new Validator($data);
    $password = $v->password('password');
    $v->validate();

    $account = AuthContext::account();
    if (!password_verify((string) ($data['current'] ?? ''), $account['senha_hash'])) {
      throw new HttpException('Senha atual incorreta.', 422, ['fields' => ['current' => 'Senha atual incorreta']]);
    }

    (new AccountModel())->setPassword((int) $account['id'], $password);
    // Encerra as outras sessões abertas; mantém a atual.
    (new SessionModel())->deleteAllForAccount((int) $account['id'], Authenticator::bearerToken());

    JsonResponse::send(['ok' => true]);
  }

  /** Plano, consumo do mês e valor estimado da conta logada. */
  public function billing(): void
  {
    $account = (new AccountModel())->findById((int) AuthContext::accountId());
    JsonResponse::send(Billing::summary($account) + ['plans' => Billing::plans()]);
  }
}
