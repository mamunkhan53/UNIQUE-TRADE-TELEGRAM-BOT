<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

try {
    $db = Novikov\Database::connect();
    if (!$db->query("SELECT GET_LOCK('novikov_migrations',10)")->fetchColumn()) {
        throw new RuntimeException('Another migration is running.');
    }
    try {
        $db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(191) PRIMARY KEY, checksum CHAR(64) NOT NULL, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        foreach (glob(dirname(__DIR__) . '/database/migrations/*.sql') as $file) {
            $name = basename($file);
            $checksum = hash_file('sha256', $file);
            $q = $db->prepare('SELECT checksum FROM schema_migrations WHERE name = ?');
            $q->execute([$name]);
            if ($old = $q->fetchColumn()) {
                if (!hash_equals($old, $checksum)) throw new RuntimeException("Applied migration changed: $name");
                continue;
            }
            // MySQL DDL auto-commits. Migrations are deliberately re-runnable.
            foreach (explode(';', file_get_contents($file)) as $sql) {
                if (trim($sql) !== '') $db->exec($sql);
            }
            $db->prepare('INSERT INTO schema_migrations (name,checksum) VALUES (?,?)')->execute([$name,$checksum]);
            echo "Applied $name\n";
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('novikov_migrations')");
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Migration failed. Check MySQL configuration and migration compatibility; no credentials are printed.\n");
    exit(1);
}
