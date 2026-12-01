<?php
declare(strict_types=1);
// Disposable local MySQL only. Never reads application database credentials.
require dirname(__DIR__).'/bootstrap.php';
use Novikov\Blockchain\{Asset,Rpc,Verifier,Deposits,DepositEndpoint};
use Novikov\Finance\{Accounts,Ledger,Policy};
use Novikov\Integrations\{Config,Vault,SchemaUpgrade};

$socket=$argv[1]??'';
if(PHP_SAPI!=='cli'||!str_starts_with($socket,'/tmp/ut-network-tests.')||!is_file(dirname($socket).'/init.log')||!file_exists($socket)||filetype($socket)!=='socket') {
    fwrite(STDERR,"Provide a dedicated /tmp/ut-network-tests.*/mysql.sock disposable server socket.\n");exit(1);
}
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$db=new PDO("mysql:unix_socket=$socket;charset=utf8mb4",'root','',$options);
if((int)$db->query('SELECT @@skip_networking')->fetchColumn()!==1)throw new RuntimeException('Disposable server must have networking disabled.');
$schema='ut_network_'.bin2hex(random_bytes(5));
$db->exec("CREATE DATABASE `$schema`");$db->exec("USE `$schema`");
$keep=in_array('--keep-for-browser',$argv,true);$checks=0;
function check(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo "PASS $label\n";}
function denies(callable $operation,string $label): void {try{$operation();}catch(DomainException|RuntimeException|PDOException $e){check(true,$label);return;}throw new LogicException('Unexpected acceptance: '.$label);}
function fixtureRpc(int $chain,string $contract,string $hash,array $changes=[]): Closure {
    $block='0x'.str_repeat('b',64);$to='0x'.str_repeat('3',40);
    $log=['address'=>$contract,'transactionHash'=>$hash,'blockHash'=>$block,'blockNumber'=>'0x3e8','logIndex'=>'0x0',
        'topics'=>[Rpc::TRANSFER,'0x'.str_repeat('0',24).str_repeat('2',40),'0x'.str_repeat('0',24).substr($to,2)],
        'data'=>'0x'.str_pad(gmp_strval(gmp_init('1000000000000000000'),16),64,'0',STR_PAD_LEFT),'removed'=>false];
    $receipt=['transactionHash'=>$hash,'blockHash'=>$block,'blockNumber'=>'0x3e8','status'=>'0x1','logs'=>[$log]];
    if(isset($changes['receipt']))$receipt=array_replace_recursive($receipt,$changes['receipt']);
    return static function(string $method,array $params)use($chain,$block,$receipt,$log,$changes) {
        return match($method) {
            'eth_chainId'=>'0x'.dechex($changes['chain']??$chain),
            'eth_blockNumber'=>'0x'.dechex($changes['head']??1100),
            'eth_getTransactionReceipt'=>array_key_exists('pending',$changes)?null:$receipt,
            'eth_getBlockByNumber'=>['hash'=>$changes['block_hash']??$block,'number'=>'0x3e8'],
            'eth_getCode'=>$changes['code']??'0x60006000',
            'eth_call'=>'0x'.dechex($changes['decimals']??18),
            'eth_getLogs'=>[$log],
            default=>throw new RuntimeException('Unexpected fixture RPC method.'),
        };
    };
}
try {
    $delimiter=';';$sql='';
    foreach(file(dirname(__DIR__).'/database/schema.sql',FILE_IGNORE_NEW_LINES) as $line) {
        if(preg_match('/^DELIMITER (\S+)$/D',$line,$m)){$delimiter=$m[1];continue;}
        if(str_starts_with(ltrim($line),'--'))continue;
        $sql.=$line."\n";
        if(str_ends_with(rtrim($sql),$delimiter)){$db->exec(substr(rtrim($sql),0,-strlen($delimiter)));$sql='';}
    }
    check(trim($sql)===''&&(int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn()===31,'fresh standalone schema has 31 tables; no old migrations or seeds');
    $legacyToken='0x'.str_repeat('1',40);
    putenv('BSC_TEST_TOKEN_CONTRACT='.$legacyToken);
    putenv('BSC_TEST_RPC_URL=https://primary-test.example.com');
    putenv('BSC_TEST_RPC_VERIFY_URL=https://independent-test.example.com');
    putenv('BSC_MAINNET_RPC_URL=https://primary-main.example.com');
    putenv('BSC_MAINNET_RPC_VERIFY_URL=https://independent-main.example.com');
    putenv('ACTIVE_BSC_CHAIN=97');
    putenv('INTEGRATION_ENCRYPTION_KEY='.str_repeat('1',64));
    (new SchemaUpgrade($db))->apply($legacyToken);
    (new SchemaUpgrade($db))->rollback();
    check((int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn()===29,'unused upgrade reverses cleanly to the original 29-table shape');
    $db->exec("INSERT INTO users(telegram_id,first_name,referral_code) VALUES (10001,'Fixture','fixture-referral')");
    $user=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO admin_users(email,password_hash,role) VALUES ('fixture-super@example.test',?,'super_admin')")
        ->execute([password_hash('Isolated-browser-password-2026',PASSWORD_ARGON2ID)]);
    $admin=(int)$db->lastInsertId();
    $db->exec("INSERT INTO ledger_accounts(code,normal_side,user_id) VALUES ('platform:custody','debit',NULL),('user:$user:available','credit',$user)");
    $ids=$db->query("SELECT code,id FROM ledger_accounts")->fetchAll(PDO::FETCH_KEY_PAIR);
    $journal=(new Ledger($db))->post('historic-test-credit','test-fixture','Historical testnet deposit fixture',[
        Accounts::entry((int)$ids['platform:custody'],'debit','1'),Accounts::entry((int)$ids["user:$user:available"],'credit','1')]);
    $testAddress='0x'.str_repeat('4',40);$hash='0x'.str_repeat('a',64);
    $db->prepare('INSERT INTO deposit_addresses(address,custody_reference,user_id,assigned_at) VALUES (?,?,?,UTC_TIMESTAMP(6))')->execute([$testAddress,'historic-test-custody',$user]);
    $db->prepare("INSERT INTO deposits(user_id,tx_hash,log_index,address,amount,confirmations,block_number,status,journal_id) VALUES (?,?,0,?,'1',30,1000,'credited',?)")->execute([$user,$hash,$testAddress,$journal]);
    $db->exec("INSERT INTO system_settings VALUES ('deposit_scan_cursor','1000'),('required_confirmations','15'),('testnet_deposits_enabled','true')");
    $before=$db->query('SELECT * FROM ledger_entries ORDER BY id')->fetchAll();
    (new SchemaUpgrade($db))->apply($legacyToken);
    (new SchemaUpgrade($db))->apply($legacyToken);
    check((int)$db->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE()")->fetchColumn()===8,'upgrade retains all eight original integrity triggers');
    check($before===$db->query('SELECT * FROM ledger_entries ORDER BY id')->fetchAll(),'additive upgrade and replay preserve immutable ledger history byte-for-byte');
    $legacy=Asset::legacy($db);$main=Asset::forChain($db,56);
    check($legacy->legacy&&$legacy->chainId===97&&!$main->legacy,'legacy token is sealed to chain 97, never interpreted as mainnet');
    check((int)$main->state($db)['deposits_enabled']===0,'upgrade never enables mainnet intake');
    $oldAccounts=new Accounts($db,$legacy);$newAccounts=new Accounts($db,$main);
    check($oldAccounts->balance($oldAccounts->user($user))==='1.000000000000000000','old 1 tUSDT balance is retained');
    check($newAccounts->balance($newAccounts->user($user))==='0.000000000000000000','mainnet begins at zero, not the historical test balance');
    denies(fn()=>(new Ledger($db))->post('mixed-network','fixture','Must reject mixed assets',[
        Accounts::entry($oldAccounts->find('platform:custody'),'debit','1'),Accounts::entry($newAccounts->user($user),'credit','1')]),'cross-network journal rejected');
    $config=new Config($db);$sentinel='safe_fixture_secret_'.str_repeat('x',32);
    $config->save('SIGNING_SERVICE_TOKEN',$sentinel,$admin);
    check($config->get('SIGNING_SERVICE_TOKEN')===$sentinel,'server resolver decrypts authenticated override');
    check(!str_contains((string)$db->query("SELECT ciphertext FROM integration_overrides WHERE setting_key='SIGNING_SERVICE_TOKEN'")->fetchColumn(),$sentinel),'stored override is not plaintext');
    $config->save('SIGNING_SERVICE_TOKEN','',$admin);
    check($config->get('SIGNING_SERVICE_TOKEN')===$sentinel,'blank replacement preserves current credential');
    $otherConfig=new Config($db);
    check($otherConfig->get('SIGNING_SERVICE_TOKEN')===$sentinel,'configuration instances share a ciphertext snapshot without revealing it');
    $config->save('SIGNING_SERVICE_TOKEN',$sentinel.'_replacement',$admin);
    check($otherConfig->get('SIGNING_SERVICE_TOKEN')===$sentinel.'_replacement','saving invalidates all configuration instances on the connection immediately');
    putenv('SIGNING_SERVICE_TOKEN=fixture_environment_fallback_not_a_real_secret');
    $config->reset('SIGNING_SERVICE_TOKEN',$admin);
    check($otherConfig->get('SIGNING_SERVICE_TOKEN')==='fixture_environment_fallback_not_a_real_secret','reset immediately restores environment fallback across configuration instances');
    $config->save('SIGNING_SERVICE_TOKEN',$sentinel,$admin);
    check(!str_contains(json_encode($config->fields()),$sentinel),'page data never includes resolved credential values');
    $sealed=Vault::seal('SIGNING_SERVICE_TOKEN',$sentinel);
    denies(fn()=>Vault::open('TELEGRAM_BOT_TOKEN',$sealed),'authenticated encryption binds the setting name');
    $tampered=base64_decode($sealed);$tampered[30]=chr(ord($tampered[30])^1);
    denies(fn()=>Vault::open('SIGNING_SERVICE_TOKEN',base64_encode($tampered)),'ciphertext tampering fails authentication');
    denies(fn()=>$config->save('MYSQL_PASSWORD','not-allowed',$admin),'database credentials cannot be edited');
    denies(fn()=>$config->save('SESSION_SECRET','not-allowed',$admin),'session credentials cannot be edited');
    denies(fn()=>$config->save('INTEGRATION_ENCRYPTION_KEY','not-allowed',$admin),'master encryption key cannot be edited');
    check(!Config::publicHttps('http://example.com')&&!Config::publicHttps('https://127.0.0.1')&&!Config::publicHttps('https://localhost')&&!Config::publicHttps('https://user:pass@example.com'),'unsafe endpoint forms rejected');
    denies(fn()=>new \Novikov\Admin\Integrations($db,['id'=>$admin,'role'=>'administrator']),'non-super administrator denied settings reads');
    denies(fn()=>(new \Novikov\Admin\Mutations($db,['id'=>$admin,'role'=>'finance_manager']))->run('integrations',['action'=>'integration_save','key'=>'SIGNING_SERVICE_TOKEN','value'=>$sentinel]),'non-super administrator denied settings writes');
    $config->save('ACTIVE_BSC_CHAIN','56',$admin);
    check(Asset::active($db)->chainId===56&&$oldAccounts->balance($oldAccounts->user($user))==='1.000000000000000000','network selection leaves old test ledger unchanged');
    foreach(['investments','withdrawals'] as $operation)denies(fn()=>(new Policy($db))->enabled($operation),'mainnet '.$operation.' fail closed');
    denies(fn()=>new Asset(56,$legacyToken),'unapproved mainnet token rejected');
    $good=fixtureRpc(56,Asset::MAINNET_USDT,$hash);
    check((new Rpc('https://provider.example.com',56,$good))->transfer($hash,0,Asset::MAINNET_USDT,15)['ready'],'valid mainnet fixture has canonical successful confirmed transfer');
    foreach([
        'wrong chain'=>['chain'=>97],
        'failed receipt'=>['receipt'=>['status'=>'0x0']],
        'noncanonical block'=>['block_hash'=>'0x'.str_repeat('c',64)],
        'wrong token emitter'=>['receipt'=>['logs'=>[['address'=>$legacyToken]]]],
        'wrong transaction identity'=>['receipt'=>['logs'=>[['transactionHash'=>'0x'.str_repeat('d',64)]]]],
        'wrong log block'=>['receipt'=>['logs'=>[['blockHash'=>'0x'.str_repeat('d',64)]]]],
        'native BNB without token log'=>['receipt'=>['logs'=>[]]],
        'removed log'=>['receipt'=>['logs'=>[['removed'=>true]]]],
        'wrong decimals'=>['decimals'=>6],
        'no token contract code'=>['code'=>'0x'],
    ] as $label=>$change) {
        // array_replace_recursive cannot remove the log array: handle BNB explicitly.
        $transport=fixtureRpc(56,Asset::MAINNET_USDT,$hash,$change);
        if($label==='native BNB without token log')$transport=static function($method,$params)use($good){$v=$good($method,$params);if($method==='eth_getTransactionReceipt')$v['logs']=[];return $v;};
        denies(fn()=>(new Rpc('https://provider.example.com',56,$transport))->transfer($hash,0,Asset::MAINNET_USDT,15),$label.' rejected');
    }
    check(!(new Rpc('https://provider.example.com',56,fixtureRpc(56,Asset::MAINNET_USDT,$hash,['head'=>1010])))->transfer($hash,0,Asset::MAINNET_USDT,15)['ready'],'insufficient confirmations never become ready');
    $disagree=fn($url,$chain)=>new Rpc($url,$chain,fixtureRpc($chain,Asset::MAINNET_USDT,$hash,str_contains($url,'independent')?['receipt'=>['logs'=>[['data'=>'0x'.str_pad('1bc16d674ec80000',64,'0',STR_PAD_LEFT)]]]]:[]));
    denies(fn()=>(new Verifier($db,$main,$disagree))->verify($hash,0,15),'provider amount disagreement fails closed');
    $factory=fn($url,$chain)=>new Rpc($url,$chain,fixtureRpc($chain,Asset::MAINNET_USDT,$hash));
    $db->prepare('UPDATE finance_assets SET deposits_enabled=1,scan_cursor=1000,validated_fingerprint=?,validated_at=UTC_TIMESTAMP(6),scheduler_seen_at=UTC_TIMESTAMP(6) WHERE chain_id=56')->execute([$main->fingerprint($db)]);
    $mainAddress='0x'.str_repeat('3',40);
    $db->prepare('INSERT INTO deposit_addresses(address,custody_reference,user_id,assigned_at,chain_id,token_contract) VALUES (?,?,?,UTC_TIMESTAMP(6),56,?)')->execute([$mainAddress,'mainnet-reviewed-fixture',$user,$main->contract]);
    $db->exec("CREATE TRIGGER fail_test_notification BEFORE INSERT ON financial_notifications FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated injected failure'");
    denies(fn()=>(new Deposits($db,$main,$factory))->verifyAndCredit($hash,0),'notification failure rolls back the financial event atomically');
    check($newAccounts->balance($newAccounts->user($user))==='0.000000000000000000','failed event cannot leave a partially credited mainnet balance');
    $db->exec('DROP TRIGGER fail_test_notification');
    check((new Deposits($db,$main,$factory))->verifyAndCredit($hash,0)==='credited','successful retry credits independently verified mainnet fixture');
    check((new Deposits($db,$main,$factory))->verifyAndCredit($hash,0)==='duplicate','duplicate event is harmless');
    check($newAccounts->balance($newAccounts->user($user))==='1.000000000000000000'&&$oldAccounts->balance($oldAccounts->user($user))==='1.000000000000000000','same transaction hash on distinct networks creates isolated balances');
    check((int)$db->query("SELECT COUNT(*) FROM financial_notifications WHERE chain_id=56")->fetchColumn()===1,'notification event recorded exactly once in its asset scope');
    $window=(new Deposits($db,$main,$factory))->scanWindow();
    check($window['from']===1000&&$window['to']===1086&&$window['next_cursor']===1087&&$window['duplicates']===1,'bounded scan reports exact finalized range and replay without double credit');
    check((int)$legacy->state($db)['scan_cursor']===1000,'mainnet scan does not move testnet cursor');
    check((new \Novikov\Finance\Reconciliation($db))->run()['deposit_posting_mismatch']===[],'reconciliation matches both legacy and mainnet deposit accounts');
    $config->save('DEPOSIT_JOB_TOKEN',str_repeat('s',48),$admin);
    check(!DepositEndpoint::authenticated($db,'Bearer wrong')&&DepositEndpoint::authenticated($db,'Bearer '.str_repeat('s',48)),'scheduler authorization fails closed without exposing the token');
    denies(fn()=>$main->enabled($db),'changing scheduler token clears mainnet heartbeat readiness');
    $db->exec("UPDATE finance_assets SET scheduler_seen_at=UTC_TIMESTAMP(6) WHERE chain_id=56");
    $config->save('BSC_MAINNET_RPC_URL','https://changed-provider.example.com',$admin);
    check(!(bool)$main->state($db)['deposits_enabled']&&$main->state($db)['validated_at']===null,'RPC replacement disables intake and clears stale validation');
    $beforeHeartbeat=$newAccounts->balance($newAccounts->user($user));
    $heartbeat=DepositEndpoint::run($db,'Bearer '.str_repeat('s',48));
    check($heartbeat['status']==='disabled'&&$main->state($db)['scheduler_seen_at']!==null&&$newAccounts->balance($newAccounts->user($user))===$beforeHeartbeat,'authenticated scheduler heartbeat while disabled never credits balances');
    $mode=(string)$db->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    $db->exec("SET SESSION sql_mode=CONCAT(@@SESSION.sql_mode,',ONLY_FULL_GROUP_BY')");
    (new \Novikov\Admin\Operations($db,['id'=>$admin,'role'=>'super_admin']))->data('reports','',1);
    $db->prepare('SET SESSION sql_mode=?')->execute([$mode]);
    check(true,'network-scoped balance reports work with strict SQL grouping');
    $page=(new \Novikov\Admin\Integrations($db,['id'=>$admin,'role'=>'super_admin']))->data();
    ob_start();$data=$page;$base='';$csrf='fixture-csrf';$adminView=['id'=>$admin,'role'=>'super_admin'];$adminSaved=$admin;$admin=$adminView;$canAudit=true;require dirname(__DIR__).'/views/integrations.php';$html=ob_get_clean();$admin=$adminSaved;
    check(!str_contains($html,$sentinel)&&!str_contains($html,str_repeat('s',48)),'rendered HTML never leaks stored secret values');
    check(!str_contains(json_encode($db->query('SELECT action,reason FROM admin_activity_logs')->fetchAll()),$sentinel),'audit records contain setting names, not credential values');
    denies(fn()=>(new SchemaUpgrade($db))->rollback(),'guarded downgrade refuses to discard new-asset history or encrypted settings');
    echo "Passed $checks network-isolation checks. All monetary transfers above were local fixtures, not blockchain broadcasts.\n";
    if($keep) {
        // Persist ONLY this newly created disposable database for one browser pass.
        $browserPassword='Isolated-browser-password-2026';$sessionKey='isolated-browser-session-key-not-a-production-secret';
        $db->prepare("INSERT INTO admin_users(email,password_hash,role) VALUES ('fixture-reader@example.test',?,'administrator')")->execute([password_hash($browserPassword,PASSWORD_ARGON2ID)]);
        $nonce=random_bytes(24);$mfa=base64_encode($nonce.sodium_crypto_secretbox('JBSWY3DPEHPK3PXP',$nonce,hash('sha256',$sessionKey,true)));
        $q=$db->prepare("INSERT INTO admin_security(admin_id,mfa_secret,recovery_codes) SELECT id,?,'[]' FROM admin_users");$q->execute([$mfa]);
        $db->exec("CREATE USER IF NOT EXISTS 'ut_browser'@'localhost' IDENTIFIED BY 'Isolated-browser-password-2026'");
        $db->exec("GRANT ALL PRIVILEGES ON `$schema`.* TO 'ut_browser'@'localhost'");
        file_put_contents(dirname($socket).'/browser-database',$schema);
        echo "Browser fixture ready: $schema on the supplied isolated socket. No live credentials used.\n";
    }
}finally {if(!$keep)$db->exec("DROP DATABASE `$schema`");}
