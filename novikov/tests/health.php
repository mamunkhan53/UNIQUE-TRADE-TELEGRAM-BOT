<?php
declare(strict_types=1);

// Run with php -n so PDO MySQL is unavailable: liveness must not require it.
$entry = dirname(__DIR__) . '/public/index.php';
foreach (['', '/admin'] as $base) {
    foreach (['GET', 'HEAD', 'POST'] as $method) {
        $expectedStatus = $method === 'POST' ? 405 : 200;
        $expectedBody = match ($method) {
            'GET' => '{"status":"ok"}',
            'HEAD' => '',
            default => '{"error":"method_not_allowed"}',
        };
        $code = 'putenv(' . var_export('BASE_PATH=' . $base, true) . ');'
            . '$_SERVER["REQUEST_URI"]=' . var_export($base . '/healthz', true) . ';'
            . '$_SERVER["REQUEST_METHOD"]=' . var_export($method, true) . ';'
            . 'register_shutdown_function(static function (): void {'
            . 'if (http_response_code() !== ' . $expectedStatus
            . ' || (function_exists("session_status") && session_status() === PHP_SESSION_ACTIVE)) {'
            . 'fwrite(STDERR, "Unexpected response status or active session."); exit(1); }});'
            . 'require ' . var_export($entry, true) . ';';
        $process = proc_open(
            [PHP_BINARY, '-n', '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) throw new RuntimeException('Cannot start isolated health check.');
        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0 || $body !== $expectedBody || $errors !== '') {
            throw new RuntimeException("Health check failed for $method at base '$base'.");
        }
    }
}
echo "Passed 6 isolated health checks without PDO MySQL or session initialization.\n";
