<?php

namespace App\Controllers;

use App\Auth\AuthContext;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Validator;
use App\Models\WebhookModel;
use App\Services\WebhookDispatcher;
use App\Services\WebhookEvents;
use App\Services\WebhookUrl;

final class WebhookController
{
  private WebhookModel $webhooks;

  public function __construct()
  {
    $this->webhooks = new WebhookModel();
  }

  public function list(): void
  {
    $rows = $this->webhooks->list(AuthContext::accountId(), AuthContext::environment());
    JsonResponse::send(array_map([WebhookModel::class, 'present'], $rows));
  }

  public function create(array $data): void
  {
    $accountId = AuthContext::accountId();
    $environment = AuthContext::environment();
    if ($this->webhooks->count($accountId, $environment) >= WebhookModel::MAX_PER_ENVIRONMENT) {
      throw new HttpException('Limite de 10 webhooks por ambiente atingido.', 422);
    }

    $webhook = $this->webhooks->create($accountId, $environment, $this->validated($data));
    JsonResponse::send(WebhookModel::present($webhook), 201);
  }

  public function update($id, array $data): void
  {
    $this->findOrFail($id);
    $this->webhooks->update(AuthContext::accountId(), (int) $id, $this->validated($data));
    JsonResponse::send(WebhookModel::present($this->webhooks->findWithStats(AuthContext::accountId(), (int) $id)));
  }

  public function delete($id): void
  {
    $this->findOrFail($id);
    $this->webhooks->delete(AuthContext::accountId(), (int) $id);
    JsonResponse::send(['ok' => true]);
  }

  public function deliveries($id): void
  {
    $webhook = $this->findOrFail($id);
    JsonResponse::send(array_map([WebhookModel::class, 'presentDelivery'], $this->webhooks->deliveries((int) $webhook['id'])));
  }

  public function test($id): void
  {
    $webhook = $this->findOrFail($id);
    JsonResponse::send(WebhookModel::presentDelivery(WebhookDispatcher::sendTest($webhook)));
  }

  private function findOrFail($id): array
  {
    $webhook = $this->webhooks->find(AuthContext::accountId(), (int) $id);
    if (!$webhook) {
      throw new HttpException('Webhook não encontrado.', 404);
    }

    return $webhook;
  }

  private function validated(array $data): array
  {
    $v = new Validator($data);
    $name = $v->string('name', 1, 80, 'Informe um nome para o webhook.');
    $url = $v->string('url', 8, 500, 'Informe a URL de destino.');
    $email = $v->optionalString('email', 190);
    $token = $v->optionalString('authToken', 255);

    if ($url !== null && ($error = WebhookUrl::validate($url)) !== null) {
      $v->error('url', $error);
    }
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      $v->error('email', 'Informe um e-mail válido.');
    }

    $events = is_array($data['events'] ?? null) ? array_values(array_unique($data['events'])) : [];
    $invalid = array_diff($events, WebhookEvents::ALL);
    if ($events === []) {
      $v->error('events', 'Selecione ao menos um evento.');
    } elseif ($invalid !== []) {
      $v->error('events', 'Evento desconhecido: ' . implode(', ', $invalid));
    }

    $sendType = ($data['sendType'] ?? 'SEQUENTIAL') === 'NON_SEQUENTIAL' ? 'NON_SEQUENTIAL' : 'SEQUENTIAL';
    $v->validate();

    return [
      'nome' => $name,
      'url' => $url,
      'email' => $email ?? AuthContext::account()['email'],
      'eventos' => $events,
      'ativo' => !array_key_exists('enabled', $data) || (bool) $data['enabled'],
      'tipo_envio' => $sendType,
      'auth_token' => $token,
    ];
  }
}
