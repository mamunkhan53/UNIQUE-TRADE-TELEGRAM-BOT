<?php
declare(strict_types=1);

use Novikov\Finance\{Accounts, Ledger, Policy, Reconciliation, Withdrawals};
use Novikov\Investment\Service;

// Persistent fixtures below exist only in the runner's randomly named schema.
$db->exec("INSERT INTO admin_users(id,email,password_hash,role) VALUES(1,'fixture@example.invalid','not-a-login','super_admin')");
$db->exec("INSERT INTO users(id,telegram_id,first_name,referral_code) VALUES(1,1001,'Compatibility fixture','maria-one')");
$db->exec("INSERT INTO users(id,telegram_id,first_name,referral_code,referrer_id) VALUES(2,1002,'Child fixture','maria-two',1)");
$db->exec("INSERT INTO user_compliance(user_id,kyc_status,risk_status,country_code,reviewed_by) VALUES(1,'verified','clear','GB',1)");
$db->exec("INSERT INTO user_settings(user_id,terms_accepted) VALUES(1,1)");
$db->exec("INSERT INTO ledger_accounts(code,normal_side) VALUES('platform:custody','debit'),('platform:reserve','credit'),('platform:fees','credit')");
$policy = new Policy($db);
schemaReject(fn() => $policy->enabled('investments'), 'empty schema leaves testnet investment policy disabled');
$db->exec("INSERT INTO system_settings VALUES('chain_id','97'),('testnet_investments_enabled','true'),('testnet_withdrawals_enabled','true')");
schemaCheck($policy->value('chain_id') === 97 && $policy->value('testnet_investments_enabled') === true,
    'JSON numeric and boolean settings decode through PHP');
$accounts = new Accounts($db);
$available = $accounts->user(1);
$ledger = new Ledger($db);
$entries = [Accounts::entry($accounts->find('platform:custody'), 'debit', '100.000000000000000001'),
    Accounts::entry($available, 'credit', '100.000000000000000001')];
$journal = $ledger->post('smoke-credit', 'test', 'Disposable precision fixture', $entries);
schemaCheck($accounts->balance($available) === '100.000000000000000001', 'DECIMAL preserves all 18 fractional digits');
schemaCheck($ledger->post('smoke-credit', 'test', 'Disposable precision fixture', $entries) === $journal,
    'duplicate-key handling replays the original journal');
schemaReject(fn() => $ledger->post('smoke-credit', 'changed', 'Disposable precision fixture', $entries),
    'idempotency payload mismatch rejected');
schemaReject(fn() => $ledger->post('unbalanced', 'test', 'Fixture', [
    Accounts::entry($available, 'debit', '1'), Accounts::entry($available, 'credit', '2')]), 'unbalanced posting rejected');
schemaReject(fn() => $ledger->post('overspend', 'test', 'Fixture', [
    Accounts::entry($available, 'debit', '101'), Accounts::entry($accounts->find('platform:fees'), 'credit', '101')]),
    'protected account overdraft rejected');
schemaCheck((int)$db->query("SELECT COUNT(*) FROM ledger_journals WHERE idempotency_key='overspend'")->fetchColumn() === 0,
    'overdraft rolls back the journal');
schemaReject(fn() => $ledger->postEvent('rollback-event', 'test', 'Fixture', $entries, ['test' => 'rollback'],
    function(PDO $connection, int $id): void {
        $connection->exec("INSERT INTO job_runs(name,last_started_at,status,summary) VALUES('rollback',UTC_TIMESTAMP(6),'running','fixture')");
        throw new DomainException('Deliberate rollback');
    }), 'financial event callback failure rejected');
schemaCheck((int)$db->query("SELECT COUNT(*) FROM job_runs WHERE name='rollback'")->fetchColumn() === 0
    && (int)$db->query("SELECT COUNT(*) FROM ledger_journals WHERE idempotency_key='rollback-event'")->fetchColumn() === 0,
    'callback business row and journal roll back together');
$ledger->post('reserve-fixture', 'test', 'Disposable reserve fixture', [
    Accounts::entry($accounts->find('platform:custody'), 'debit', '1000'),
    Accounts::entry($accounts->find('platform:reserve'), 'credit', '1000')]);
$db->exec("INSERT INTO investment_packages(id,name,description,minimum,maximum,duration_hours,rate,active)
    VALUES(1,'Fixed fixture','Disposable test terms',1,1000,1,10,1)");
$service = new Service($db);
$id = str_repeat('a', 32);
schemaCheck($service->open(1, 1, '50', $id) === $id && $service->open(1, 1, '50', $id) === $id,
    'investment open and replay use persistent tables');
$terms = json_decode((string)$db->query("SELECT terms FROM investments WHERE id='$id'")->fetchColumn(), true, 32, JSON_THROW_ON_ERROR);
schemaCheck($terms['name'] === 'Fixed fixture' && $terms['duration_hours'] === 1, 'investment JSON terms round-trip');
$db->exec("UPDATE investments SET matures_at=TIMESTAMPADD(HOUR,-1,UTC_TIMESTAMP(6)) WHERE id='$id'");
$service->settle($id);
$count = (int)$db->query('SELECT COUNT(*) FROM ledger_journals')->fetchColumn();
$service->settle($id);
schemaCheck($accounts->balance($available) === '105.000000000000000001'
    && (int)$db->query('SELECT COUNT(*) FROM ledger_journals')->fetchColumn() === $count,
    'funded maturity pays once and preserves exact balance');
$db->exec("INSERT INTO investment_packages(id,name,description,minimum,maximum,duration_hours,rate,active,investment_type,payout_interval_hours)
    VALUES(2,'Hourly fixture','Disposable terms',1,1000,2,0.5,1,'hourly_return',1)");
$hourly = str_repeat('b', 32);
$service->open(1, 2, '10', $hourly);
$db->exec("UPDATE investments SET next_payout_at=TIMESTAMPADD(SECOND,-1,UTC_TIMESTAMP(6)) WHERE id='$hourly'");
$service->settle($hourly);
schemaCheck((int)$db->query("SELECT payouts_paid FROM investments WHERE id='$hourly'")->fetchColumn() === 1,
    'native prepared TIMESTAMPADD schedules funded hourly payout');
$db->exec("INSERT INTO withdrawal_addresses(user_id,address,verified,eligible_at)
    VALUES(1,CONCAT('0x',REPEAT('1',40)),1,TIMESTAMPADD(HOUR,-1,UTC_TIMESTAMP(6)))");
$withdrawals = new Withdrawals($db);
$withdrawal = str_repeat('c', 32);
$before = $accounts->balance($available);
schemaCheck($withdrawals->request(1, '5', $withdrawal) === $withdrawal
    && $withdrawals->request(1, '5', $withdrawal) === $withdrawal, 'withdrawal request and replay');
schemaCheck($accounts->balance($accounts->user(1, 'reserved')) === '5.050000000000000000',
    'withdrawal reserves exact net plus fee');
$withdrawals->approve($withdrawal, 1, 'Disposable fixture');
$withdrawals->reject($withdrawal, 'Disposable refund', 1);
schemaCheck($accounts->balance($available) === $before, 'withdrawal approval and rejection refund exactly once');
schemaReject(fn() => $withdrawals->reject($withdrawal, 'Repeated refund', 1), 'duplicate refund rejected');
$inbox = new Novikov\Telegram\Inbox($db);
$update = ['update_id' => 123, 'message' => ['text' => 'Русский বাংলা 😀']];
schemaCheck($inbox->accept($update) && !$inbox->accept($update), 'Telegram inbox deduplicates native prepared JSON inserts');
schemaCheck(json_decode((string)$db->query('SELECT payload FROM telegram_updates WHERE update_id=123')->fetchColumn(),
    true, 32, JSON_THROW_ON_ERROR) === $update, 'utf8mb4 Telegram JSON round-trips');
foreach (Novikov\Admin\Operations::ROUTES as $route) {
    $data = (new Novikov\Admin\Operations($db, ['id' => 1, 'role' => 'super_admin']))->data($route, '', 1);
    schemaCheck(is_array($data['rows']) && is_array($data['forms']), "PHP admin $route data path");
}
$result = (new Reconciliation($db))->run();
schemaCheck(array_sum(array_map('count', $result)) === 0, 'persistent business rows reconcile with ledger');
$db->exec("UPDATE system_settings SET setting_value='56' WHERE setting_key='chain_id'");
schemaReject(fn() => $policy->enabled('investments'), 'mainnet rejected even with testnet switch enabled');
$db->exec("UPDATE system_settings SET setting_value='97' WHERE setting_key='chain_id'");
