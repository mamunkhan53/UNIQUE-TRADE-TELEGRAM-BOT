<?php
declare(strict_types=1);
namespace Novikov\Telegram;

use PDO;

/** Request-bound queue processing: no detached work that Autoscale could terminate. */
final class WebhookDelivery
{
    public function __construct(private PDO $db, private Api $client) {}

    public function accept(array $update): array
    {
        $inserted = (new Inbox($this->db))->accept($update);
        $state = $this->state($update['update_id']);
        if (!$inserted && !$state['retry']) return $state;

        // Bound work per request. A backlog or busy worker produces a retry,
        // so Telegram retains this delivery until its queued work is handled.
        (new Worker($this->db, $this->client))->run(1);
        return $this->state($update['update_id']);
    }

    private function state(int $updateId): array
    {
        $query = $this->db->prepare('SELECT status FROM telegram_updates WHERE update_id=?');
        $query->execute([$updateId]);
        $inbox = $query->fetchColumn();
        if ($inbox === 'failed') return ['retry'=>false, 'delivery'=>'failed'];
        if ($inbox !== 'processed') return ['retry'=>true, 'delivery'=>'pending'];

        $query = $this->db->prepare('SELECT status FROM telegram_outbox WHERE update_id=?');
        $query->execute([$updateId]);
        $statuses = $query->fetchAll(PDO::FETCH_COLUMN);
        if (!$statuses || array_intersect($statuses, ['pending', 'sending'])) {
            return ['retry'=>true, 'delivery'=>'pending'];
        }
        if (in_array('uncertain', $statuses, true)) return ['retry'=>false, 'delivery'=>'uncertain'];
        if (in_array('failed', $statuses, true)) return ['retry'=>false, 'delivery'=>'failed'];
        return ['retry'=>false, 'delivery'=>'sent'];
    }
}
