<?php

namespace App\Controllers;

use App\Auth\AuthContext;
use App\Auth\Authenticator;
use App\Auth\Tokens;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Validator;
use App\Models\AccountModel;
use App\Models\Db;
use App\Models\SessionModel;
use App\Services\Mailer;

final class AuthController
{
  private AccountModel $accounts;
  private SessionModel $sessions;

  public function __construct()
  {
    $this->accounts = new AccountModel();
    $this->sessions = new SessionModel();
  }

  public function register(array $data): void
  {
    $v = new Validator($data);
    $name = $v->string('name', 3, 150, 'Informe seu nome completo.');
    $email = $v->email('email');
    $password = $v->password('password');
    $company = $v->optionalString('company', 200);
    $document = $v->digits('document', [11, 14]);
    $phone = $v->digits('phone', [10, 11]);
    $v->validate();

    if ($this->accounts->findByEmail($email)) {
      throw new HttpException('Já existe uma conta com este e-mail.', 422, ['fields' => ['email' => 'E-mail já cadastrado']]);
    }

    $account = $this->accounts->create(compact('name', 'email', 'password', 'company', 'document', 'phone'));
    JsonResponse::send($this->sessionResponse($account), 201);
  }

  public function login(array $data): void
  {
    $email = is_string($data['email'] ?? null) ? $data['email'] : '';
    $password = is_string($data['password'] ?? null) ? $data['password'] : '';
    $account = $email !== '' ? $this->accounts->findByEmail($email) : null;

    if ($account && $account['bloqueado_ate'] && strtotime($account['bloqueado_ate']) > time()) {
      throw new HttpException('Muitas tentativas sem sucesso. Tente novamente em alguns minutos.', 429);
    }

    if (!$account || !password_verify($password, $account['senha_hash'])) {
      if ($account) {
        $this->accounts->registerLoginFailure($account);
      }
      throw new HttpException('E-mail ou senha incorretos.', 401);
    }

    $this->accounts->clearLoginFailures((int) $account['id']);
    if (password_needs_rehash($account['senha_hash'], PASSWORD_DEFAULT)) {
      $this->accounts->setPassword((int) $account['id'], $password);
    }

    JsonResponse::send($this->sessionResponse($account));
  }

  public function me(): void
  {
    JsonResponse::send(AccountModel::present(AuthContext::account()));
  }

  public function logout(): void
  {
    $token = Authenticator::bearerToken();
    if ($token) {
      $this->sessions->delete($token);
    }
    JsonResponse::send(['ok' => true]);
  }

  public function forgotPassword(array $data): void
  {
    $email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
    $message = 'Se houver uma conta para este e-mail, enviaremos um link para redefinir a senha.';
    $account = $email !== '' ? $this->accounts->findByEmail($email) : null;

    if ($account) {
      $token = Tokens::random(48);
      Db::insert('INSERT INTO contas_senha_resets (conta_id, token_hash, expires_at) VALUES (?, ?, ?)', [
        $account['id'],
        Tokens::hash($token),
        date('Y-m-d H:i:s', time() + 3600),
      ]);

      $frontUrl = rtrim((string) ($_ENV['FRONT_URL'] ?? getenv('FRONT_URL') ?: 'http://localhost:5173'), '/');
      Mailer::send(
        $account['email'],
        'Redefinição de senha — MuiraSoft Emissor',
        "Olá, {$account['nome']}.\n\nPara criar uma nova senha, acesse o link abaixo (válido por 1 hora):\n"
          . "{$frontUrl}/redefinir-senha?token={$token}\n\nSe você não pediu a redefinição, ignore este e-mail."
      );
    }

    JsonResponse::send(['message' => $message]);
  }

  public function resetPassword(array $data): void
  {
    $v = new Validator($data);
    $token = $v->string('token', 10, 200, 'Link de redefinição inválido.');
    $password = $v->password('password');
    $v->validate();

    $reset = Db::one(
      'SELECT * FROM contas_senha_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?',
      [Tokens::hash($token), Db::now()]
    );
    if (!$reset) {
      throw new HttpException('Link de redefinição inválido ou expirado.', 422);
    }

    $this->accounts->setPassword((int) $reset['conta_id'], $password);
    Db::run('UPDATE contas_senha_resets SET used_at = ? WHERE id = ?', [Db::now(), $reset['id']]);
    $this->sessions->deleteAllForAccount((int) $reset['conta_id']);

    JsonResponse::send(['message' => 'Senha redefinida. Entre com a nova senha.']);
  }

  private function sessionResponse(array $account): array
  {
    $token = $this->sessions->create(
      (int) $account['id'],
      $_SERVER['REMOTE_ADDR'] ?? null,
      $_SERVER['HTTP_USER_AGENT'] ?? null
    );

    return ['token' => $token, 'user' => AccountModel::present($account)];
  }
}
