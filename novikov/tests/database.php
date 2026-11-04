<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

use Novikov\Database;
use Novikov\Finance\Ledger;

// Temporary tables shadow real tables on this connection only. Fixtures never
// enter the application's financial records and disappear on disconnect.
$checks = 0;
function verify(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException($label);
    $checks++;
}
function reject(callable $operation, string $label): void {
    try { $operation(); } catch (DomainException) { verify(true, $label); return; }
    throw new RuntimeException($label);
}
try {
    $db = Database::connect();
    foreach (['ledger_accounts','ledger_journals','ledger_entries'] as $table) {
        // Capture column definitions before shadowing the persistent table.
        $columns = $db->query("SHOW COLUMNS FROM `$table`")->fetchAll();
        $definitions = [];
        foreach ($columns as $column) {
            $definition = '`' . $column['Field'] . '` ' . $column['Type'];
            $definition .= $column['Null'] === 'YES' ? ' NULL' : ' NOT NULL';
            if ($column['Extra'] === 'auto_increment') $definition .= ' AUTO_INCREMENT PRIMARY KEY';
            if ($column['Field'] === 'created_at') $definition .= ' DEFAULT CURRENT_TIMESTAMP(6)';
            $definitions[] = $definition;
        }
        if ($table === 'ledger_journals') $definitions[] = 'UNIQUE (idempotency_key)';
        $db->exec("CREATE TEMPORARY TABLE `$table` (" . implode(',', $definitions) . ') ENGINE=InnoDB');
    }
    $db->exec("INSERT INTO ledger_accounts (id,code,normal_side,prevent_negative) VALUES (1,'test_asset','debit',1),(2,'test_user','credit',1)");
    $ledger = new Ledger($db);
    $entries = [
        ['account'=>1,'side'=>'debit','amount'=>'5.050000000000000001'],
        ['account'=>2,'side'=>'credit','amount'=>'5.050000000000000001'],
    ];
    $id = $ledger->post('test-credit','test','Temporary integration fixture',$entries);
    verify($id > 0, 'journal creation');
    verify((int)$db->query('SELECT COUNT(*) FROM ledger_entries')->fetchColumn() === 2, 'balanced pair persisted');
    verify($db->query('SELECT amount FROM ledger_entries LIMIT 1')->fetchColumn() === '5.050000000000000001', 'decimal precision');
    verify($ledger->post('test-credit','test','Temporary integration fixture',$entries) === $id, 'idempotent replay');
    verify((int)$db->query('SELECT COUNT(*) FROM ledger_entries')->fetchColumn() === 2, 'replay no duplicate');
    reject(fn() => $ledger->post('test-credit','changed','Temporary integration fixture',$entries), 'key payload mismatch');
    $unbalanced = $entries;
    $unbalanced[0]['amount'] = '6';
    reject(fn() => $ledger->post('unbalanced','test','Fixture',$unbalanced), 'unbalanced rejection');
    $spend = [
        ['account'=>1,'side'=>'credit','amount'=>'6'],
        ['account'=>2,'side'=>'debit','amount'=>'6'],
    ];
    reject(fn() => $ledger->post('overspend','test','Fixture',$spend), 'negative balance rejection');
    verify((int)$db->query('SELECT COUNT(*) FROM ledger_journals')->fetchColumn() === 1, 'failed operations roll back');
    $spend[0]['amount'] = $spend[1]['amount'] = '5.050000000000000001';
    $ledger->post('spend','test','Fixture',$spend);
    verify(bccomp((string)$db->query("SELECT SUM(CASE WHEN side='credit' THEN amount ELSE -amount END) FROM ledger_entries WHERE account_id=2")->fetchColumn(), '0',18) === 0, 'exact depletion');
    reject(fn() => $ledger->post('spend-again','test','Fixture',$spend), 'second spend rejected');
    echo "$checks database ledger checks passed using isolated temporary tables.\n";
} catch (Throwable $e) {
    $driver = $e instanceof PDOException ? (int)($e->errorInfo[1] ?? 0) : 0;
    fwrite(STDERR, "Database test failed (type " . get_class($e) . ", driver $driver). Details suppressed to protect connection information.\n");
    exit(1);
}
