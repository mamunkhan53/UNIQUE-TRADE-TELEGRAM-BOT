<?php
declare(strict_types=1);

sqlReject($db, "INSERT INTO users (id,telegram_id,first_name,referral_code,referrer_id) VALUES (100,100,'Fixture','self',100)", 1644, 'insert self-referral trigger rejects');
verify((int)$db->query('SELECT COUNT(*) FROM users WHERE id=100')->fetchColumn() === 0, 'rejected self-referral is rolled back');
$db->exec("INSERT INTO users (id,telegram_id,first_name,referral_code) VALUES (101,101,'Fixture','parent')");
$db->exec("INSERT INTO users (id,telegram_id,first_name,referral_code,referrer_id) VALUES (102,102,'Fixture','child',101)");
sqlReject($db, 'UPDATE users SET referrer_id=102 WHERE id=102', 1644, 'update self-referral trigger rejects');
verify((int)$db->query('SELECT referrer_id FROM users WHERE id=102')->fetchColumn() === 101, 'failed update preserves valid referral');
sqlReject($db, 'UPDATE users SET referrer_id=999999 WHERE id=102', 1452, 'referrer foreign key enforced');
sqlReject($db, "INSERT INTO ledger_accounts (code,user_id,normal_side) VALUES ('orphan',999999,'credit')", 1452, 'account owner foreign key enforced');
sqlReject($db, "INSERT INTO ledger_entries (journal_id,account_id,side,amount) VALUES (999999,1,'debit',1)", 1452, 'entry journal foreign key enforced');
$journal = (int)$db->query('SELECT MIN(id) FROM ledger_journals')->fetchColumn();
sqlReject($db, "INSERT INTO ledger_entries (journal_id,account_id,side,amount) VALUES ($journal,999999,'debit',1)", 1452, 'entry account foreign key enforced');
sqlReject($db, 'DELETE FROM ledger_accounts WHERE id=1', 1451, 'referenced account cannot be deleted');
sqlReject($db, "DELETE FROM ledger_journals WHERE id=$journal", 1451, 'referenced journal cannot be deleted');
foreach (['0','-1'] as $amount) {
    try {
        $db->exec("INSERT INTO ledger_entries (journal_id,account_id,side,amount) VALUES ($journal,1,'debit',$amount)");
        throw new RuntimeException('Non-positive amount accepted');
    } catch (PDOException $e) {
        verify(in_array((int)$e->errorInfo[1], [3819,4025], true), 'positive amount check enforced');
    }
}
