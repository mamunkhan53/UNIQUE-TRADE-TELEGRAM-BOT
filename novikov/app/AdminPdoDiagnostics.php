<?php
declare(strict_types=1);
namespace Novikov;

use PDOException;

/** Temporary server-only diagnostics. Never log raw PDO messages or trace arguments. */
final class AdminPdoDiagnostics
{
    public const ENABLED = true;

    public static function details(PDOException $error, string $operation): array
    {
        $info = $error->errorInfo ?? [];
        $state = $info[0] ?? '';
        if (!is_string($state) || !preg_match('/^[A-Z0-9]{5}$/D', $state)) {
            $state = preg_match('/SQLSTATE\[([A-Z0-9]{5})\]/', $error->getMessage(), $match)
                ? $match[1] : 'unknown';
        }
        $driver = is_numeric($info[1] ?? null) ? (int)$info[1] : null;
        $raw = (string)($info[2] ?? $error->getMessage());
        // Server messages may embed account names, hostnames, SQL and parameter values.
        // Only reconstruct recognized diagnostic wording with allowlisted metadata.
        $message = match ($driver) {
            1044 => 'Access denied for user [redacted] to database [redacted]',
            1045 => 'Access denied for user [redacted] (credential details redacted)',
            1049 => 'Unknown database [redacted]',
            1054 => 'Unknown column [redacted]; inspect the failing source operation',
            1142, 1143 => 'Command denied to user [redacted] (object details redacted)',
            1146 => 'Table [redacted] does not exist',
            1226 => 'User [redacted] has exceeded an account resource limit',
            2002, 2003 => 'Database connection failed (network/socket details redacted)',
            default => 'Unrecognized PDO message withheld to protect credentials and SQL values',
        };
        $resource = null;
        $limit = null;
        if ($driver === 1226) {
            if (preg_match("/has exceeded the '([a-z_]+)' resource \\(current value: ([0-9]+)\\)/", $raw, $match)
                && in_array($match[1], ['max_connections_per_hour', 'max_user_connections',
                    'max_queries_per_hour', 'max_questions', 'max_updates', 'max_connections'], true)) {
                $resource = $match[1];
                $limit = (int)$match[2];
                $message = "User [redacted] has exceeded the '$resource' resource (current value: $limit)";
            }
        }
        $root = dirname(__DIR__) . '/';
        $file = str_starts_with($error->getFile(), $root)
            ? 'novikov/' . substr($error->getFile(), strlen($root)) : '[outside application]';
        return [
            'exception' => 'PDOException',
            'sqlstate' => $state,
            'driver_code' => $driver,
            'exception_code' => preg_match('/^[A-Z0-9]{1,5}$/D', (string)$error->getCode())
                ? (string)$error->getCode() : 'unknown',
            'message' => $message,
            'resource' => $resource,
            'limit' => $limit,
            'operation' => in_array($operation, [
                'PDO connection establishment', 'SELECT VERSION()', "SET time_zone = '+00:00'",
                'administrator request SQL',
            ], true) ? $operation : '[unrecognized operation]',
            'file' => $file,
            'line' => $error->getLine(),
        ];
    }
}
