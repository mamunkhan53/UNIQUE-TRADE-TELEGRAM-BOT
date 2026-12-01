<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

// Disposable local schema only. Never use MYSQL_DSN or real Telegram credentials.
$socket = $argv[1] ?? '';
if (!str_starts_with($socket, '/tmp/') || !file_exists($socket)) {
    throw new RuntimeException('Provide the socket of a separately initialized disposable MySQL server under /tmp.');
}
$db = new PDO('mysql:unix_socket=' . $socket . ';dbname=telegram_webhook_test;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,
]);
if ($db->query('SELECT @@socket')->fetchColumn() !== $socket) {
    throw new RuntimeException('Unexpected server socket.');
}
if ((int)$db->query('SELECT COUNT(*) FROM telegram_updates')->fetchColumn() !== 0
    || (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
    throw new RuntimeException('Fixtures require a freshly initialized standalone test schema.');
}
$api = new class implements Novikov\Telegram\Api {
    public int $calls = 0;
    public array $response = ['state'=>'sent', 'code'=>200, 'result'=>[]];
    public function call(string $method, array $payload): array
    {
        $this->calls++;
        return $this->response;
    }
};
$delivery = new Novikov\Telegram\WebhookDelivery($db, $api);
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$update = static function (int $id): array {
    return Novikov\Telegram\Update::parse(json_encode([
        'update_id'=>$id,
        'message'=>['message_id'=>$id, 'chat'=>['id'=>90001, 'type'=>'private'],
            'from'=>['id'=>90001, 'is_bot'=>false, 'first_name'=>'Isolated test'], 'text'=>'/start'],
    ], JSON_THROW_ON_ERROR));
};
$result = $delivery->accept($update(1));
$assert($result === ['retry'=>false, 'delivery'=>'sent'] && $api->calls === 1, '/start did not send a response.');
$delivery->accept($update(1));
$assert($api->calls === 1, 'Duplicate delivery sent a second response.');
$assert((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'Duplicate user created.');

$api->response = ['state'=>'retry', 'code'=>429, 'delay'=>60];
$result = $delivery->accept($update(2));
$assert($result['retry'] && $api->calls === 2, 'Rate limit was not retained for retry.');
$delivery->accept($update(2));
$assert($api->calls === 2, 'Rate-limit delay was ignored.');
$db->exec("UPDATE telegram_outbox SET available_at=TIMESTAMPADD(SECOND,-1,UTC_TIMESTAMP(6)) WHERE update_id=2");
$api->response = ['state'=>'sent', 'code'=>200, 'result'=>[]];
$assert($delivery->accept($update(2))['delivery'] === 'sent', 'Rate-limit retry did not recover.');

$api->response = ['state'=>'uncertain', 'code'=>0];
$assert($delivery->accept($update(3))['delivery'] === 'uncertain', 'Ambiguous send was not retained.');
$before = $api->calls;
$delivery->accept($update(3));
$assert($api->calls === $before, 'Ambiguous send was automatically repeated.');

$api->response = ['state'=>'failed', 'code'=>403];
$assert($delivery->accept($update(4))['delivery'] === 'failed', 'Permanent rejection was hidden.');
$before = $api->calls;
$delivery->accept($update(4));
$assert($api->calls === $before, 'Permanent rejection was automatically repeated.');

$lock = new PDO('mysql:unix_socket=' . $socket . ';dbname=telegram_webhook_test', 'root', '');
$lock->query("SELECT GET_LOCK('novikov_telegram_worker',0)");
$assert($delivery->accept($update(5))['retry'], 'Busy worker did not request retry.');
$lock->query("SELECT RELEASE_LOCK('novikov_telegram_worker')");
$api->response = ['state'=>'sent', 'code'=>200, 'result'=>[]];
$assert($delivery->accept($update(5))['delivery'] === 'sent', 'Busy-worker retry did not recover.');
$assert((int)$db->query('SELECT COUNT(*) FROM ledger_entries')->fetchColumn() === 0, 'Start messages created ledger movements.');
echo "Passed $checks isolated webhook-delivery checks; no live database or Telegram messages used.\n";
