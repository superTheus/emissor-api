<?php

namespace App\Controllers;

use App\Auth\AuthContext;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Validator;
use App\Models\ApiKeyModel;

final class ApiKeyController
{
  private ApiKeyModel $keys;

  public function __construct()
  {
    $this->keys = new ApiKeyModel();
  }

  public function list(): void
  {
    $rows = $this->keys->list(AuthContext::accountId(), AuthContext::environment());
    JsonResponse::send(array_map([ApiKeyModel::class, 'present'], $rows));
  }

  public function create(array $data): void
  {
    $v = new Validator($data);
    $name = $v->string('name', 1, 80, 'Informe um nome para a chave.');
    $expiresAt = null;
    if (!empty($data['expires_at'])) {
      $time = strtotime((string) $data['expires_at']);
      if ($time === false || $time <= time()) {
        $v->error('expires_at', 'A data de expiração precisa estar no futuro.');
      } else {
        $expiresAt = date('Y-m-d H:i:s', $time);
      }
    }
    $v->validate();

    $accountId = AuthContext::accountId();
    $environment = AuthContext::environment();
    if ($this->keys->countActive($accountId, $environment) >= ApiKeyModel::MAX_ACTIVE_PER_ENVIRONMENT) {
      throw new HttpException('Limite de 10 chaves ativas por ambiente atingido. Revogue uma chave para gerar outra.', 422);
    }

    [$key, $secret] = $this->keys->create($accountId, $environment, $name, $expiresAt);
    JsonResponse::send(ApiKeyModel::present($key) + ['secret' => $secret], 201);
  }

  public function revoke($id): void
  {
    $key = $this->keys->revoke(AuthContext::accountId(), (int) $id);
    if (!$key) {
      throw new HttpException('Chave não encontrada.', 404);
    }

    JsonResponse::send(ApiKeyModel::present($key));
  }
}
