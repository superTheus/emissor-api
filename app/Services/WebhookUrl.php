<?php

namespace App\Services;

use App\Models\Connection;

/**
 * Valida URLs de webhook. Fora do ambiente de desenvolvimento, exige HTTPS e
 * bloqueia endereços privados/reservados, para que um cliente não use os webhooks
 * para alcançar a rede interna do servidor.
 */
final class WebhookUrl
{
  public static function validate(string $url): ?string
  {
    $parts = parse_url($url);
    $scheme = strtolower($parts['scheme'] ?? '');
    $host = $parts['host'] ?? '';

    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || strlen($url) > 500) {
      return 'Informe uma URL válida, começando com http:// ou https://.';
    }

    if (self::isDevelopment()) {
      return null;
    }

    if ($scheme !== 'https') {
      return 'Use uma URL HTTPS.';
    }

    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if ($ips === []) {
      return 'Não foi possível resolver o domínio da URL.';
    }

    foreach ($ips as $ip) {
      if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return 'A URL aponta para um endereço de rede privado.';
      }
    }

    return null;
  }

  private static function isDevelopment(): bool
  {
    Connection::loadEnvironment();

    return strtolower((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'production')) === 'development';
  }
}
