<?php
declare(strict_types=1);

// Explicit local socket only: never read the configured application's credentials.
require dirname(__DIR__) . '/bootstrap.php';

$socket = $argv[1] ?? '';
if ($argc !== 2 || !str_starts_with($socket, '/') || strpbrk($socket, ";\r\n\0") !== false || !file_exists($socket)
    || filetype($socket) !== 'socket') {
    fwrite(STDERR, "Usage: php novikov/tests/schema-mariadb.php /absolute/path/to/disposable/server.sock\n");
    exit(1);
}
$checks = 0;
function schemaCheck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException($label);
    $checks++;
    echo "PASS $label\n";
}
function schemaReject(callable $operation, string $label, ?int $driver = null): void {
    try { $operation(); }
    catch (PDOException $e) {
        if ($driver === null) throw $e;
        schemaCheck((int)($e->errorInfo[1] ?? 0) === $driver, $label);
        return;
    } catch (DomainException $e) {
        if ($driver !== null) throw $e;
        schemaCheck(true, $label);
        return;
    }
    throw new RuntimeException("$label: unexpectedly accepted");
}
function schemaSqlReject(PDO $db, string $sql, int $driver, string $label): void {
    schemaReject(fn() => $db->exec($sql), $label, $driver);
}

$suffix = bin2hex(random_bytes(8));
$schema = "novikov_test_$suffix";
$user = "ns_user_$suffix";
$role = "ns_role_$suffix";
$created = $userCreated = $roleCreated = false;
$failed = false;
try {
    $dsn = "mysql:unix_socket=$socket;charset=utf8mb4";
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];
    $control = new PDO($dsn, 'root', '', $options);
    $version = (string)$control->query('SELECT VERSION()')->fetchColumn();
    schemaCheck(stripos($version, 'MariaDB') !== false
        && preg_match('/^(\d+\.\d+\.\d+)/', $version, $match) === 1
        && version_compare($match[1], '11.8.9', '>='), 'MariaDB 11.8.9+ server required');
    schemaCheck((int)$control->query('SELECT @@skip_networking')->fetchColumn() === 1,
        'disposable server has networking disabled');
    echo "Server: $version; PHP: " . PHP_VERSION . "\n";
    $control->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    $control->exec("USE `$schema`");
    // Interpret the CLI DELIMITER directives without running any migrations.
    $delimiter = ';';
    $statement = '';
    foreach (file(dirname(__DIR__) . '/database/schema.sql', FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^DELIMITER (\S+)$/', $line, $match)) {
            if (trim($statement) !== '') throw new RuntimeException('Unterminated schema statement');
            $delimiter = $match[1];
            continue;
        }
        if (str_starts_with(ltrim($line), '--')) continue;
        $statement .= $line . "\n";
        if (str_ends_with(rtrim($statement), $delimiter)) {
            $control->exec(substr(rtrim($statement), 0, -strlen($delimiter)));
            $statement = '';
        }
    }
    schemaCheck(trim($statement) === '', 'standalone schema loaded completely');
    $tables = $control->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    schemaCheck(count($tables) === 29, 'all 29 standalone tables created');
    schemaCheck(count($control->query('SHOW TRIGGERS')->fetchAll()) === 8, 'all eight triggers created');
    foreach ($tables as $table) {
        schemaCheck((int)$control->query("SELECT COUNT(*) FROM `$table`")->fetchColumn() === 0,
            "$table contains no seed data");
    }
    schemaCheck(!in_array('schema_migrations', $tables, true), 'no legacy migrations executed');
    // Fresh credentials exist only in this process and this disposable server.
    $password = bin2hex(random_bytes(24));
    $control->exec("CREATE USER '$user'@'localhost' IDENTIFIED BY " . $control->quote($password));
    $userCreated = true;
    $control->exec("GRANT ALL ON `$schema`.* TO '$user'@'localhost'");
    putenv("MYSQL_DSN=$dsn;dbname=$schema");
    putenv("MYSQL_USER=$user");
    putenv("MYSQL_PASSWORD=$password");
    putenv('MYSQL_SSL_CA'); // The explicit local socket does not use remote TLS.
    $db = Novikov\Database::connect();
    schemaCheck($db->query('SELECT @@session.time_zone')->fetchColumn() === '+00:00',
        'PHP connection accepts MariaDB and sets UTC');
    schemaCheck(!(bool)$db->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'PHP uses native prepared statements');
    require __DIR__ . '/schema-smoke.php';
    require __DIR__ . '/schema-constraints.php';

    // Reconnect with the actual generated runtime role, not the schema owner.
    foreach (Novikov\RuntimeGrants::statements($schema, $role) as $index => $sql) {
        $control->exec($sql);
        if ($index === 0) $roleCreated = true;
    }
    $db = null;
    $control->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$user'@'localhost'");
    $control->exec("GRANT `$role` TO '$user'@'localhost'");
    $control->exec("SET DEFAULT ROLE `$role` FOR '$user'@'localhost'");
    $runtime = Novikov\Database::connect();
    schemaCheck($runtime->query('SELECT CURRENT_ROLE()')->fetchColumn() === $role, 'MariaDB default runtime role active');
    $runtimeLedger = new Novikov\Finance\Ledger($runtime);
    $runtimeEntries = [
        Novikov\Finance\Accounts::entry($accounts->find('platform:custody'), 'debit', '1'),
        Novikov\Finance\Accounts::entry($available, 'credit', '1'),
    ];
    $runtimeId = $runtimeLedger->post('runtime-smoke', 'test', 'Disposable role fixture', $runtimeEntries);
    schemaCheck($runtimeId > 0, 'restricted PHP role posts with account locking');
    schemaCheck($runtimeLedger->post('runtime-smoke', 'test', 'Disposable role fixture', $runtimeEntries) === $runtimeId,
        'restricted PHP role replays without duplication');
    foreach (['ledger_accounts', 'ledger_journals', 'ledger_entries'] as $table) {
        schemaSqlReject($runtime, "UPDATE $table SET id=id", $table === 'ledger_accounts' ? 1644 : 1142,
            "runtime cannot mutate $table");
        foreach (["DELETE FROM $table", "TRUNCATE TABLE $table", "ALTER TABLE $table ADD tampered INT", "DROP TABLE $table"] as $sql) {
            schemaSqlReject($runtime, $sql, 1142, "runtime denied: $sql");
        }
    }
    schemaSqlReject($runtime, 'DROP TRIGGER trg_ledger_entries_no_delete', 1142, 'runtime cannot drop triggers');
    schemaSqlReject($runtime, "UPDATE system_settings SET setting_value='true'", 1142, 'runtime cannot enable financial switches');
    $runtime->beginTransaction();
    $runtime->query('SELECT * FROM users WHERE id=1 FOR UPDATE')->fetch();
    $runtime->rollBack();
    schemaCheck(true, 'restricted role can lock users');
    $runtimeAuth = new Novikov\AdminAuth($runtime, str_repeat('x', 32));
    schemaCheck($runtimeAuth->login('missing@example.invalid', 'invalid', '127.0.0.1') === 'invalid',
        'restricted role executes login throttle and audit writes');
    $runtime = null;
    echo "$checks MariaDB standalone schema checks passed.\n";
} catch (Throwable $e) {
    $failed = true;
    $driver = $e instanceof PDOException ? (int)($e->errorInfo[1] ?? 0) : 0;
    $label = $e instanceof RuntimeException && !$e instanceof PDOException ? $e->getMessage() : 'database failure';
    fwrite(STDERR, "MariaDB schema check failed: $label (" . get_class($e) . ", driver $driver, "
        . basename($e->getFile()) . ':' . $e->getLine() . ").\n");
} finally {
    foreach (['db', 'runtime', 'control'] as $name) {
        if (isset($$name) && $$name instanceof PDO && $$name->inTransaction()) $$name->rollBack();
    }
    if (isset($control)) {
        try {
            if ($created) $control->exec("DROP DATABASE `$schema`");
            if ($userCreated) $control->exec("DROP USER '$user'@'localhost'");
            if ($roleCreated) $control->exec("DROP ROLE `$role`");
            echo "Disposable schema, login and role removed.\n";
        } catch (Throwable) {
            $failed = true;
            fwrite(STDERR, "Cleanup failed; remove $schema, $user and $role on the disposable server.\n");
        }
    }
}
exit($failed ? 1 : 0);
