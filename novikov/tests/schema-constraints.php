<?php
declare(strict_types=1);

// These checks run as schema owner: failures prove constraints/triggers, not grants.
$journal = (int)$db->query('SELECT MIN(id) FROM ledger_journals')->fetchColumn();
schemaSqlReject($db, "INSERT INTO users(id,telegram_id,first_name,referral_code,referrer_id) VALUES(100,100,'Self','self',100)",
    1644, 'self-referral insert trigger');
schemaSqlReject($db, 'UPDATE users SET referrer_id=id WHERE id=2', 1644, 'self-referral update trigger');
schemaCheck((int)$db->query('SELECT referrer_id FROM users WHERE id=2')->fetchColumn() === 1,
    'failed self-referral update preserves relationship');
foreach (['ledger_accounts', 'ledger_journals', 'ledger_entries'] as $table) {
    $beforeRows = $db->query("SELECT * FROM $table ORDER BY id")->fetchAll();
    schemaSqlReject($db, "UPDATE $table SET id=id", 1644, "$table immutable update trigger");
    schemaSqlReject($db, "DELETE FROM $table", 1644, "$table immutable delete trigger");
    schemaSqlReject($db, "REPLACE INTO $table SELECT * FROM $table LIMIT 1", 1644, "$table REPLACE blocked");
    schemaCheck($db->query("SELECT * FROM $table ORDER BY id")->fetchAll() === $beforeRows,
        "$table rows unchanged after mutation attempts");
}
schemaSqlReject($db, 'UPDATE users SET referrer_id=999999 WHERE id=2', 1452, 'referrer foreign key');
schemaSqlReject($db, "INSERT INTO ledger_accounts(code,user_id,normal_side) VALUES('orphan',999999,'credit')", 1452, 'account owner foreign key');
schemaSqlReject($db, "INSERT INTO ledger_entries(journal_id,account_id,side,amount) VALUES(999999,1,'debit',1)", 1452, 'entry journal foreign key');
schemaSqlReject($db, "INSERT INTO ledger_entries(journal_id,account_id,side,amount) VALUES($journal,999999,'debit',1)", 1452, 'entry account foreign key');
schemaSqlReject($db, 'DELETE FROM users WHERE id=1', 1451, 'referenced user deletion restricted');
schemaSqlReject($db, "INSERT INTO users(telegram_id,first_name,referral_code) VALUES(1001,'Duplicate','duplicate')", 1062, 'unique Telegram identity');
schemaSqlReject($db, "INSERT INTO ledger_journals(idempotency_key,payload_hash,reference,reason)
    SELECT idempotency_key,payload_hash,reference,reason FROM ledger_journals LIMIT 1", 1062, 'unique journal idempotency key');

// MariaDB reports CHECK violations as 4025 (MySQL uses 3819).
foreach ([
    'admin active flag' => "UPDATE admin_users SET active=2 WHERE id=1",
    'user setting flags' => "UPDATE user_settings SET terms_accepted=2 WHERE user_id=1",
    'uppercase country format' => "UPDATE user_compliance SET country_code='gb' WHERE user_id=1",
    'account negative flag' => "INSERT INTO ledger_accounts(code,normal_side,prevent_negative) VALUES('bad-flag','debit',2)",
    'journal lowercase hash' => "INSERT INTO ledger_journals(idempotency_key,payload_hash,reference,reason) VALUES('bad-hash',REPEAT('A',64),'test','test')",
    'positive entry amount' => "INSERT INTO ledger_entries(journal_id,account_id,side,amount) VALUES($journal,1,'debit',0)",
    'negative entry amount' => "INSERT INTO ledger_entries(journal_id,account_id,side,amount) VALUES($journal,1,'debit',-1)",
    'package amount range' => "UPDATE investment_packages SET maximum=0 WHERE id=1",
    'package duration' => "UPDATE investment_packages SET duration_hours=0 WHERE id=1",
    'package rate' => "UPDATE investment_packages SET rate=101 WHERE id=1",
    'package active flag' => "UPDATE investment_packages SET active=2 WHERE id=1",
    'package schedule' => "UPDATE investment_packages SET payout_interval_hours=1 WHERE id=1",
    'withdrawal wallet verified flag' => "UPDATE withdrawal_addresses SET verified=2 WHERE user_id=1",
    'withdrawal wallet lowercase format' => "UPDATE withdrawal_addresses SET address=CONCAT('0x',REPEAT('A',40)) WHERE user_id=1",
    'deposit wallet format' => "INSERT INTO deposit_addresses(address,custody_reference) VALUES(CONCAT('0x',REPEAT('G',40)),'bad')",
    'deposit wallet assignment pair' => "INSERT INTO deposit_addresses(address,custody_reference,user_id) VALUES(CONCAT('0x',REPEAT('2',40)),'bad-pair',1)",
    'investment ID format' => "UPDATE investments SET id=REPEAT('z',32) WHERE id=REPEAT('b',32)",
    'investment principal' => "UPDATE investments SET principal=0 WHERE id=REPEAT('b',32)",
    'investment settlement evidence' => "UPDATE investments SET status='completed' WHERE id=REPEAT('b',32)",
    'withdrawal ID format' => "UPDATE withdrawals SET id=REPEAT('z',32)",
    'withdrawal address format' => "UPDATE withdrawals SET address=CONCAT('0x',REPEAT('G',40))",
    'withdrawal amounts' => "UPDATE withdrawals SET total=1",
    'withdrawal tx hash' => "UPDATE withdrawals SET tx_hash='bad'",
    'completed withdrawal evidence' => "UPDATE withdrawals SET status='completed',tx_hash=NULL",
    'funding hash' => "INSERT INTO reserve_funding(tx_hash,log_index,amount,journal_id,evidence) VALUES('bad',0,1,$journal,'fixture')",
    'funding amount' => "INSERT INTO reserve_funding(tx_hash,log_index,amount,journal_id,evidence) VALUES(CONCAT('0x',REPEAT('1',64)),0,0,$journal,'fixture')",
    'funding evidence' => "INSERT INTO reserve_funding(tx_hash,log_index,amount,journal_id,evidence) VALUES(CONCAT('0x',REPEAT('1',64)),0,1,$journal,' ')",
    'login attempt bound' => "INSERT INTO admin_login_limits VALUES(REPEAT('a',64),31,1)",
    'paired reset fields' => "INSERT INTO admin_security(admin_id,recovery_codes,reset_hash) VALUES(1,'[]',REPEAT('a',64))",
    'invalid JSON settings' => "INSERT INTO system_settings VALUES('bad-json','{')",
    'invalid JSON terms' => "UPDATE investments SET terms='{' WHERE id=REPEAT('b',32)",
    'invalid JSON Telegram' => "UPDATE telegram_updates SET payload='{' WHERE update_id=123",
] as $label => $sql) {
    schemaSqlReject($db, $sql, 4025, "CHECK enforced: $label");
}
$db->exec("INSERT INTO deposits(id,user_id,tx_hash,log_index,address,amount,block_number)
    VALUES(1,1,CONCAT('0x',REPEAT('3',64)),0,CONCAT('0x',REPEAT('1',40)),1,1)");
foreach (['amount=0', "tx_hash='bad'", "address='bad'", "status='credited',journal_id=NULL"] as $change) {
    schemaSqlReject($db, "UPDATE deposits SET $change WHERE id=1", 4025, "deposit CHECK: $change");
}
$db->exec("INSERT INTO performance_results(investment_id,payout,evidence,approved_by) VALUES(REPEAT('b',32),0,'Fixture',1)");
schemaSqlReject($db, "UPDATE performance_results SET payout=-1", 4025, 'performance payout check');
schemaSqlReject($db, "UPDATE performance_results SET evidence=' '", 4025, 'performance evidence check');
$db->exec("INSERT INTO referral_commissions(investment_id,beneficiary_id,level,amount,journal_id)
    VALUES(REPEAT('a',32),2,1,1,$journal)");
schemaSqlReject($db, "UPDATE referral_commissions SET level=3", 4025, 'referral level check');
schemaSqlReject($db, "UPDATE referral_commissions SET amount=0", 4025, 'referral amount check');

// MariaDB JSON is LONGTEXT plus JSON_VALID, not MySQL's binary JSON type.
$type = $db->query("SELECT DATA_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='system_settings' AND COLUMN_NAME='setting_value'")->fetchColumn();
schemaCheck($type === 'longtext', 'MariaDB JSON storage difference recorded and validation enforced');
$db->exec("INSERT INTO admin_users(id,email,password_hash,role) VALUES(3,'deletable@example.invalid','invalid','analyst')");
$db->exec("INSERT INTO admin_security(admin_id,recovery_codes) VALUES(3,'[]')");
$db->exec("INSERT INTO admin_activity_logs(admin_id,action,reason) VALUES(3,'fixture','Disposable')");
$db->exec("UPDATE user_compliance SET reviewed_by=3 WHERE user_id=1");
$db->exec("DELETE FROM admin_users WHERE id=3");
schemaCheck((int)$db->query('SELECT COUNT(*) FROM admin_security WHERE admin_id=3')->fetchColumn() === 0,
    'ON DELETE CASCADE removes administrator security');
schemaCheck($db->query('SELECT reviewed_by FROM user_compliance WHERE user_id=1')->fetchColumn() === null
    && $db->query("SELECT admin_id FROM admin_activity_logs WHERE action='fixture'")->fetchColumn() === null,
    'ON DELETE SET NULL preserves compliance and audit records');
$db->beginTransaction();
$db->exec("INSERT INTO ledger_journals(idempotency_key,payload_hash,reference,reason) VALUES('rollback-trigger',REPEAT('a',64),'test','test')");
$rollbackJournal = (int)$db->lastInsertId();
$db->exec("INSERT INTO ledger_entries(journal_id,account_id,side,amount) VALUES($rollbackJournal,1,'debit',1)");
$db->rollBack();
schemaCheck((int)$db->query("SELECT COUNT(*) FROM ledger_journals WHERE idempotency_key='rollback-trigger'")->fetchColumn() === 0,
    'append-only triggers allow transaction rollback');
