<?php

namespace App\Services\Fiscal;

/** Arredondamentos e rateios monetários da NF-e/NFC-e, sempre em centavos. */
final class FiscalMath
{
  public static function money($value): float
  {
    return round((float) $value, 2);
  }

  /** Valor do item: quantidade × valor unitário, arredondado como a SEFAZ confere (vProd). */
  public static function itemTotal($quantity, $unitValue): float
  {
    return self::money((float) $quantity * (float) $unitValue);
  }

  /**
   * Rateia $total proporcionalmente a $weights sem perder nem sobrar centavo
   * (método dos maiores restos). As chaves de $weights são preservadas.
   *
   * @param array<int|string, float|int|string> $weights
   * @return array<int|string, float>
   */
  public static function allocate($total, array $weights): array
  {
    $result = array_fill_keys(array_keys($weights), 0.0);
    $cents = (int) round((float) $total * 100);
    $weightSum = 0.0;
    foreach ($weights as $weight) {
      $weightSum += max(0.0, (float) $weight);
    }

    if ($cents <= 0 || $weightSum <= 0.0) {
      return $result;
    }

    $allocated = 0;
    $remainders = [];
    foreach ($weights as $key => $weight) {
      $exact = $cents * (max(0.0, (float) $weight) / $weightSum);
      $floor = (int) floor($exact);
      $result[$key] = $floor;
      $allocated += $floor;
      $remainders[$key] = $exact - $floor;
    }

    arsort($remainders);
    foreach (array_keys($remainders) as $key) {
      if ($allocated >= $cents) {
        break;
      }
      $result[$key]++;
      $allocated++;
    }

    return array_map(static fn(int $value): float => $value / 100, $result);
  }
}
