<?php

namespace App\Http;

/** Validação simples de payloads, devolvendo 422 com os campos inválidos. */
final class Validator
{
  private array $errors = [];

  public function __construct(private array $data)
  {
  }

  public function string(string $field, int $min = 1, int $max = 255, ?string $message = null): ?string
  {
    $value = $this->data[$field] ?? null;
    if (!is_string($value) || mb_strlen(trim($value)) < $min || mb_strlen(trim($value)) > $max) {
      $this->errors[$field] = $message ?? "Campo {$field} inválido.";
      return null;
    }

    return trim($value);
  }

  public function optionalString(string $field, int $max = 255): ?string
  {
    $value = $this->data[$field] ?? null;
    if ($value === null || $value === '') {
      return null;
    }
    if (!is_string($value) || mb_strlen($value) > $max) {
      $this->errors[$field] = "Campo {$field} inválido.";
      return null;
    }

    return trim($value);
  }

  public function email(string $field): ?string
  {
    $value = $this->string($field, 3, 190, 'Informe um e-mail válido.');
    if ($value !== null && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
      $this->errors[$field] = 'Informe um e-mail válido.';
      return null;
    }

    return $value;
  }

  public function password(string $field): ?string
  {
    $value = $this->data[$field] ?? null;
    if (!is_string($value) || strlen($value) < 8 || strlen($value) > 200) {
      $this->errors[$field] = 'A senha precisa ter entre 8 e 200 caracteres.';
      return null;
    }

    return $value;
  }

  public function digits(string $field, array $lengths): ?string
  {
    $value = preg_replace('/\D/', '', (string) ($this->data[$field] ?? ''));
    if ($value === '') {
      return null;
    }
    if (!in_array(strlen($value), $lengths, true)) {
      $this->errors[$field] = "Campo {$field} incompleto.";
      return null;
    }

    return $value;
  }

  public function error(string $field, string $message): void
  {
    $this->errors[$field] = $message;
  }

  public function validate(): void
  {
    if ($this->errors !== []) {
      throw new HttpException(reset($this->errors), 422, ['fields' => $this->errors]);
    }
  }
}
