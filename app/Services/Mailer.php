<?php

namespace App\Services;

use App\Models\Connection;

/**
 * Envio de e-mails transacionais (redefinição de senha, avisos de webhook).
 *
 * Com MAIL_ENABLED=true usa mail() do PHP com MAIL_FROM como remetente.
 * Caso contrário, apenas registra no log de erros: útil em desenvolvimento.
 * Para produção, troque por um provedor SMTP/transacional.
 */
final class Mailer
{
  public static function send(string $to, string $subject, string $body): bool
  {
    Connection::loadEnvironment();
    $enabled = strtolower((string) ($_ENV['MAIL_ENABLED'] ?? getenv('MAIL_ENABLED') ?: '')) === 'true';

    if (!$enabled) {
      error_log("[Mailer] Para: {$to} | Assunto: {$subject}\n{$body}");
      return true;
    }

    $from = (string) ($_ENV['MAIL_FROM'] ?? getenv('MAIL_FROM') ?: 'nao-responda@muirasoft.com.br');
    $headers = [
      'From: MuiraSoft <' . $from . '>',
      'Content-Type: text/plain; charset=UTF-8',
    ];

    return mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers));
  }
}
