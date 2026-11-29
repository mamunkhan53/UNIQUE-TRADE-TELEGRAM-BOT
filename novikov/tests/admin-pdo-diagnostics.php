<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

$error = new PDOException(
    "SQLSTATE[42000] [1226] User 'private-account' has exceeded the 'max_connections_per_hour' resource (current value: 500)",
    1226
);
$error->errorInfo = ['42000', 1226, "User 'private-account' has exceeded the 'max_connections_per_hour' resource (current value: 500)"];
$details = Novikov\AdminPdoDiagnostics::details($error, 'PDO connection establishment');
if ($details['sqlstate'] !== '42000' || $details['driver_code'] !== 1226
    || $details['resource'] !== 'max_connections_per_hour' || $details['limit'] !== 500
    || str_contains(json_encode($details), 'private-account')) {
    throw new RuntimeException('Quota diagnostic or account redaction failed.');
}
foreach ([1045, 1049, 1054, 1146, 1064, 1062, 2002] as $driver) {
    $error = new PDOException('password=do-not-log; token=never-log; sensitive SQL values');
    $error->errorInfo = ['HY000', $driver, $error->getMessage()];
    $details = Novikov\AdminPdoDiagnostics::details($error, 'password=do-not-log');
    if (str_contains(json_encode($details), 'do-not-log')
        || str_contains(json_encode($details), 'never-log')
        || str_contains(json_encode($details), 'sensitive SQL values')) {
        throw new RuntimeException('Diagnostic leaked untrusted message or operation text.');
    }
}
$error = new PDOException('SQLSTATE[HY000] [2002] private connection details', 2002);
$details = Novikov\AdminPdoDiagnostics::details($error, 'PDO connection establishment');
if ($details['sqlstate'] !== 'HY000') throw new RuntimeException('SQLSTATE fallback failed.');
echo "Passed 9 sanitized PDO diagnostic checks.\n";
