<?php
// Teste de fumaça (banco real): numeração travada e emissões pendentes.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Models\Db;
use App\Services\Fiscal\FiscalSequence;
use App\Services\Fiscal\PendingEmissions;

$cnpj = '99999999000191';
$check = static function (bool $ok, string $label): void {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . "\n";
    if (!$ok) { $GLOBALS['failed'] = true; }
};
$failed = false;

Db::run("INSERT INTO empresa (cnpj, serie_nfce_homologacao, numero_nfce_homologacao) VALUES (?, 3, 10)", [$cnpj]);
$id = (int) Db::one('SELECT id FROM empresa WHERE cnpj = ?', [$cnpj])['id'];

try {
    $check(FiscalSequence::current($id, 65, 2) === ['serie' => 3, 'numero' => 10], 'lê série/número da NFC-e homologação');

    FiscalSequence::advancePast($id, 65, 2, 10);
    FiscalSequence::advancePast($id, 65, 2, 5);
    $check(FiscalSequence::current($id, 65, 2)['numero'] === 11, 'advancePast avança e nunca volta');

    $inside = FiscalSequence::withLock($cnpj, 65, 2, static function () use ($cnpj) {
        $other = new PDO('mysql:host=' . getenv('DB_SERVER') . ';dbname=' . getenv('DB_NAME'), getenv('DB_USER'), getenv('DB_PASS'));
        $free = $other->query("SELECT IS_FREE_LOCK('" . FiscalSequence::lockName($cnpj, 65, 2) . "')")->fetchColumn();
        return (int) $free;
    });
    $check($inside === 0, 'lock fica ocupado para outra conexão durante a emissão');
    $free = (int) Db::one('SELECT IS_FREE_LOCK(?) AS f', [FiscalSequence::lockName($cnpj, 65, 2)])['f'];
    $check($free === 1, 'lock é liberado ao final');

    try {
        FiscalSequence::withLock($cnpj, 65, 2, static function () { throw new RuntimeException('falha'); });
    } catch (RuntimeException $e) {
    }
    $free = (int) Db::one('SELECT IS_FREE_LOCK(?) AS f', [FiscalSequence::lockName($cnpj, 65, 2)])['f'];
    $check($free === 1, 'lock é liberado mesmo com exceção');

    $row = ['chave' => str_repeat('1', 44), 'empresa' => $cnpj, 'tipo' => 'NFCE', 'modelo' => 65, 'ambiente' => 2,
        'serie' => 3, 'numero' => 11, 'tp_emis' => 9, 'status' => PendingEmissions::CONTINGENCY, 'xml' => '<NFe/>'];
    PendingEmissions::store($row);
    PendingEmissions::store($row); // idempotente
    $check(PendingEmissions::highestNumber($cnpj, 65, 2, 3) === 11, 'highestNumber considera a pendência');
    $check(count(PendingEmissions::forSequence($cnpj, 65, 2, 3, [PendingEmissions::CONTINGENCY])) === 1, 'forSequence filtra por status');
    $due = array_filter(PendingEmissions::due([PendingEmissions::CONTINGENCY], 50), static fn($r) => $r['empresa'] === $cnpj);
    $check(count($due) === 1, 'due devolve a contingência');
    PendingEmissions::touch($row['chave'], 'timeout');
    PendingEmissions::markStatus($row['chave'], PendingEmissions::REJECTED, 'Rejeição 999');
    $found = PendingEmissions::find($row['chave']);
    $check($found['status'] === 'rejeitada' && (int) $found['tentativas'] === 2 && $found['motivo'] === 'Rejeição 999', 'touch/markStatus registram tentativas e motivo');
    PendingEmissions::delete($row['chave']);
    $check(PendingEmissions::find($row['chave']) === null, 'delete remove a pendência');
} finally {
    Db::run('DELETE FROM emissoes_pendentes WHERE empresa = ?', [$cnpj]);
    Db::run('DELETE FROM empresa WHERE id = ?', [$id]);
}

exit($failed ? 1 : 0);
