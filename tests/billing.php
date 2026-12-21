<?php
declare(strict_types=1);

// Regras de cobrança sem banco: estimativa, carência, bloqueio e avisos de consumo.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\Billing;

$assertions = 0;
function check(bool $condition, string $message): void
{
    global $assertions;
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Cobrança: ' . $message);
    }
}

$inicial = ['preco_mensal' => '49.00', 'cnpjs_incluidos' => 1, 'notas_incluidas' => 300, 'preco_nota_excedente' => '0.1500', 'preco_cnpj_extra' => null];
$pro = ['preco_mensal' => '149.00', 'cnpjs_incluidos' => 5, 'notas_incluidas' => 2000, 'preco_nota_excedente' => '0.1000', 'preco_cnpj_extra' => '15.00'];

// Estimativa
$e = Billing::estimate($inicial, 250, 1);
check($e['total'] === 49.0 && $e['overage_notes'] === 0, 'dentro da franquia cobra só a mensalidade');

$e = Billing::estimate($inicial, 420, 1);
check($e['overage_notes'] === 120 && $e['overage_amount'] === 18.0 && $e['total'] === 67.0, 'excedente: 120 × 0,15 = 18');

$e = Billing::estimate($inicial, 10, 2);
check($e['cnpj_limit_exceeded'] === true && $e['extra_cnpjs_amount'] === 0.0, 'plano sem CNPJ extra sinaliza limite');

$e = Billing::estimate($pro, 2500, 7);
check($e['overage_amount'] === 50.0 && $e['extra_cnpjs'] === 2 && $e['extra_cnpjs_amount'] === 30.0 && $e['total'] === 229.0, 'profissional com excedente e CNPJs extras');
check($e['cnpj_limit_exceeded'] === false, 'plano com CNPJ extra não sinaliza limite');

// Ciclo
$p = Billing::period(strtotime('2026-12-06 10:00:00'));
check($p['cycle'] === '2026-12' && $p['start'] === '2026-12-01 00:00:00' && $p['end'] === '2027-01-01 00:00:00', 'ciclo é o mês civil');

// Status e carência
$now = strtotime('2026-12-20 12:00:00');
check(Billing::effectiveStatus(['status_cobranca' => 'ativa'], $now) === 'ativa', 'ativa continua ativa');
check(Billing::effectiveStatus(['status_cobranca' => 'inadimplente', 'inadimplente_desde' => '2026-12-15 12:00:00'], $now) === 'inadimplente', 'dentro da carência continua inadimplente');
check(Billing::effectiveStatus(['status_cobranca' => 'inadimplente', 'inadimplente_desde' => '2026-12-10 12:00:00'], $now) === 'suspensa', 'carência vencida vira suspensa');
check(Billing::effectiveStatus([], $now) === 'ativa', 'conta sem colunas de cobrança (migração pendente) é ativa');

// Bloqueio
check(Billing::blockReason(['tipo' => 'paga', 'status_cobranca' => 'ativa'], $now) === null, 'paga ativa emite');
check(Billing::blockReason(['tipo' => 'paga', 'status_cobranca' => 'inadimplente', 'inadimplente_desde' => '2026-12-18 00:00:00'], $now) === null, 'inadimplente na carência emite');
check(Billing::blockReason(['tipo' => 'paga', 'status_cobranca' => 'suspensa'], $now) !== null, 'suspensa não emite');
check(Billing::blockReason(['tipo' => 'vitalicia', 'status_cobranca' => 'suspensa'], $now) === null, 'vitalícia nunca é bloqueada');

// Avisos de consumo
check(Billing::warningLevel(239, 300) === null, 'abaixo de 80% sem aviso');
check(Billing::warningLevel(240, 300) === 80, '80% exato avisa');
check(Billing::warningLevel(300, 300) === 100, '100% avisa');
check(Billing::warningLevel(900, 300) === 100, 'acima da franquia continua 100');
check(Billing::warningLevel(5, 0) === null, 'franquia zero não avisa');

echo "Cobrança: {$assertions} verificações aprovadas, sem acesso ao banco.\n";
