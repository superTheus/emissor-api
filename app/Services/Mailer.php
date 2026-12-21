<?php

namespace App\Services;

use App\Models\Connection;
use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Envio de e-mails transacionais (redefinição de senha, avisos de webhook).
 *
 * Com MAIL_HOST preenchido, envia via SMTP (PHPMailer) usando as variáveis
 * MAIL_* do .env. Sem MAIL_HOST, apenas registra no log de erros: útil em
 * desenvolvimento. MAIL_ENABLED=false força o modo log mesmo com SMTP configurado.
 */
final class Mailer
{
  public static function send(string $to, string $subject, string $body): bool
  {
    Connection::loadEnvironment();

    $host = self::env('MAIL_HOST');
    $enabled = strtolower(self::env('MAIL_ENABLED', 'true')) !== 'false';

    if (!$enabled || $host === '') {
      error_log("[Mailer] Para: {$to} | Assunto: {$subject}\n{$body}");
      return true;
    }

    $mail = new PHPMailer(true);

    try {
      $mail->isSMTP();
      $mail->Host = $host;
      $mail->Port = (int) self::env('MAIL_PORT', '465');
      $mail->Timeout = (int) self::env('MAIL_TIMEOUT', '15');
      $mail->CharSet = PHPMailer::CHARSET_UTF8;

      $encryption = strtolower(self::env('MAIL_ENCRYPTION', 'ssl'));
      if ($encryption === 'ssl' || $encryption === 'smtps') {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
      } elseif ($encryption === 'tls' || $encryption === 'starttls') {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
      } else {
        $mail->SMTPSecure = '';
        $mail->SMTPAutoTLS = false;
      }

      $username = self::env('MAIL_USERNAME');
      if ($username !== '') {
        $mail->SMTPAuth = true;
        $mail->Username = $username;
        $mail->Password = self::env('MAIL_PASSWORD');
      }

      $fromAddress = self::env('MAIL_FROM_ADDRESS', self::env('MAIL_FROM', $username ?: 'nao-responda@muirasoft.com.br'));
      $mail->setFrom($fromAddress, self::env('MAIL_FROM_NAME', 'MuiraSoft'));

      $replyTo = self::env('MAIL_REPLY_TO');
      if ($replyTo !== '') {
        $mail->addReplyTo($replyTo);
      }

      $mail->addAddress($to);
      $mail->Subject = $subject;
      $mail->isHTML(false);
      $mail->Body = $body;

      return $mail->send();
    } catch (MailerException $e) {
      error_log("[Mailer] Falha ao enviar para {$to} ({$subject}): " . $mail->ErrorInfo);
      return false;
    }
  }

  private static function env(string $key, string $default = ''): string
  {
    $value = $_ENV[$key] ?? getenv($key);
    if ($value === false || $value === null || $value === '') {
      return $default;
    }
    return (string) $value;
  }
}
