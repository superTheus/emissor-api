<?php

namespace App\Models;

use PDO;

/** Conexão compartilhada para os Models de conta, chaves e webhooks. */
final class Db
{
  private static ?PDO $pdo = null;

  public static function pdo(): PDO
  {
    if (self::$pdo === null) {
      self::$pdo = (new Connection())->openConnection();
      // CURRENT_TIMESTAMP do banco no mesmo fuso do PHP (index.php usa America/Manaus).
      self::$pdo->exec("SET time_zone = '" . date('P') . "'");
    }

    return self::$pdo;
  }

  public static function set(?PDO $pdo): void
  {
    self::$pdo = $pdo;
  }

  public static function one(string $sql, array $params = []): ?array
  {
    $stmt = self::pdo()->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
  }

  public static function all(string $sql, array $params = []): array
  {
    $stmt = self::pdo()->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
  }

  public static function run(string $sql, array $params = []): int
  {
    $stmt = self::pdo()->prepare($sql);
    $stmt->execute($params);

    return $stmt->rowCount();
  }

  public static function insert(string $sql, array $params = []): int
  {
    self::run($sql, $params);

    return (int) self::pdo()->lastInsertId();
  }

  public static function now(): string
  {
    return date('Y-m-d H:i:s');
  }
}
