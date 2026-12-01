<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo '{"error":"Method not allowed"}';
    exit;
}
try {
    $db=Novikov\Database::connect();
    $config=new Novikov\Integrations\Config($db);
    Novikov\Telegram\Update::authenticate(
        $config->get('TELEGRAM_WEBHOOK_SECRET'),
        $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''
    );
} catch (InvalidArgumentException) {
    http_response_code(403); echo '{"error":"Forbidden"}'; exit;
} catch (Throwable) {
    http_response_code(503); echo '{"error":"Webhook not configured"}'; exit;
}
try {
    $body = file_get_contents('php://input', false, null, 0, 65537);
    $update = Novikov\Telegram\Update::parse($body === false ? '' : $body);
} catch (InvalidArgumentException) {
    // Authenticated unsupported update types must not cause endless retries.
    http_response_code(200); echo '{"ok":true,"ignored":true}'; exit;
}
try {
    $delivery = new Novikov\Telegram\WebhookDelivery(
        $db,
        new Novikov\Telegram\Client($config->get('TELEGRAM_BOT_TOKEN'))
    );
    $result = $delivery->accept($update);
    if ($result['retry']) {
        http_response_code(503);
        header('Retry-After: 5');
        echo '{"error":"Message processing pending"}';
        exit;
    }
    if (in_array($result['delivery'], ['failed', 'uncertain'], true)) {
        // Telegram acknowledgement is not a claim that the response was sent.
        // These terminal outcomes require review, not automatic duplicate sends.
        error_log('UNIQUE TRADE Telegram delivery requires operator review: ' . $result['delivery']);
    }
    echo json_encode(['ok'=>true, 'delivery'=>$result['delivery']], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $diagnostic = $e instanceof PDOException && Novikov\AdminPdoDiagnostics::ENABLED
        ? json_encode(Novikov\AdminPdoDiagnostics::details(
            $e, Novikov\Database::diagnosticOperation()
        ), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
        : get_class($e);
    error_log('UNIQUE TRADE Telegram request failed: ' . $diagnostic);
    http_response_code(503);
    header('Retry-After: 5');
    echo '{"error":"Temporarily unavailable"}';
}
