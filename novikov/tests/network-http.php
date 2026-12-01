<?php
declare(strict_types=1);
// Short-lived loopback HTTP regression tests against the disposable fixture only.
require dirname(__DIR__).'/bootstrap.php';
$socket=$argv[1]??'';
if(PHP_SAPI!=='cli'||!str_starts_with($socket,'/tmp/ut-network-tests.')||!file_exists($socket)||filetype($socket)!=='socket')exit(1);
$schema=trim((string)@file_get_contents(dirname($socket).'/browser-database'));
if(!preg_match('/^ut_network_[a-f0-9]{10}$/D',$schema))throw new RuntimeException('Run network-isolation.php --keep-for-browser first.');
$session='isolated-browser-session-key-not-a-production-secret';
$env=['PATH'=>getenv('PATH')?:'/usr/bin','MYSQL_DSN'=>"mysql:unix_socket=$socket;dbname=$schema;charset=utf8mb4",
    'MYSQL_USER'=>'ut_browser','MYSQL_PASSWORD'=>'Isolated-browser-password-2026','SESSION_SECRET'=>$session,
    'INTEGRATION_ENCRYPTION_KEY'=>str_repeat('1',64),'BSC_TEST_TOKEN_CONTRACT'=>'0x'.str_repeat('1',40),
    'BSC_TEST_RPC_URL'=>'https://primary-test.example.com','BSC_TEST_RPC_VERIFY_URL'=>'https://independent-test.example.com'];
foreach(['PHPRC','PHP_INI_SCAN_DIR'] as $name)if(getenv($name)!==false)$env[$name]=getenv($name);
$socketCheck=new PDO($env['MYSQL_DSN'],$env['MYSQL_USER'],$env['MYSQL_PASSWORD']);
if((int)$socketCheck->query('SELECT @@skip_networking')->fetchColumn()!==1)throw new RuntimeException('Not an isolated server.');
$socketCheck->exec('UPDATE admin_security SET last_step=-1');
$listener=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$port=(int)substr(strrchr(stream_socket_get_name($listener,false),':'),1);fclose($listener);
$root=dirname(__DIR__,2);$log=dirname($socket).'/http-test.log';
$server=proc_open([PHP_BINARY,'-d','display_errors=0','-S',"127.0.0.1:$port",'-t',$root.'/novikov/public',$root.'/novikov/router.php'],
    [0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,$root,$env);
if(!is_resource($server))throw new RuntimeException('Cannot start isolated HTTP test process.');
$checks=0;
function httpCheck(bool $ok,string $message): void {global $checks;if(!$ok)throw new RuntimeException($message);echo "PASS $message\n";$checks++;}
function req(string $path,array &$cookies,?array $form=null): array {
    global $port;
    $handle=curl_init("http://127.0.0.1:$port$path");$headers=[];
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['Cookie: '.implode('; ',$cookies)],
        CURLOPT_HEADERFUNCTION=>static function($curl,$line)use(&$cookies,&$headers){$headers[]=$line;if(preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i',$line,$m))$cookies[$m[1]]=$m[1].'='.$m[2];return strlen($line);}];
    if($form!==null){$options[CURLOPT_POST]=true;$options[CURLOPT_POSTFIELDS]=http_build_query($form);}
    curl_setopt_array($handle,$options);$body=curl_exec($handle);$status=curl_getinfo($handle,CURLINFO_RESPONSE_CODE);curl_close($handle);
    if($body===false)throw new RuntimeException('Isolated HTTP request failed.');
    return [$status,$body,implode('',$headers)];
}
function csrf(string $html): string {if(!preg_match('/name="csrf" value="([^"]+)"/',$html,$m))throw new RuntimeException('Missing form CSRF token.');return html_entity_decode($m[1]);}
function login(string $email,array &$cookies): void {
    [$status,$body]=req('/login',$cookies);
    [$status]=req('/login',$cookies,['csrf'=>csrf($body),'email'=>$email,'password'=>'Isolated-browser-password-2026']);
    httpCheck($status===303,'fixture password login requires second factor');
    [$status,$body]=req('/mfa',$cookies);
    [$status]=req('/mfa',$cookies,['csrf'=>csrf($body),'code'=>Novikov\Totp::code('JBSWY3DPEHPK3PXP',intdiv(time(),30))]);
    httpCheck($status===303,'fixture second factor authenticates without bypassing authorization');
}
try {
    $ready=false;
    for($i=0;$i<30;$i++){if($connection=@fsockopen('127.0.0.1',$port,$errno,$error,0.1)){fclose($connection);$ready=true;break;}usleep(50000);}
    httpCheck($ready,'isolated HTTP server started');
    $cookies=[];[$status]=req('/jobs/deposits',$cookies);httpCheck($status===405,'scheduler GET rejected before database access');
    [$status]=req('/jobs/deposits',$cookies,[]);httpCheck($status===403,'unauthenticated scheduler POST rejected');
    [$status,$body,$headers]=req('/integrations',$cookies);httpCheck($status===303&&str_contains($headers,'/login'),'anonymous settings request redirects to sign-in');
    login('fixture-super@example.test',$cookies);
    [$status,$body]=req('/integrations',$cookies);httpCheck($status===200&&str_contains($body,'Integrations'),'authenticated Super Admin can open integration controls');
    $token=csrf($body);$secret='replacement_fixture_'.str_repeat('z',32);
    [$status]=req('/integrations',$cookies,['action'=>'integration_save','key'=>'SIGNING_SERVICE_TOKEN','value'=>$secret]);httpCheck($status===403,'missing CSRF cannot update credentials');
    [$status]=req('/integrations',$cookies,['csrf'=>$token,'action'=>'integration_save','key'=>'SIGNING_SERVICE_TOKEN','value'=>$secret]);httpCheck($status===303,'valid authorized credential replacement redirects after save');
    [$status,$body]=req('/integrations',$cookies);httpCheck($status===200&&!str_contains($body,$secret),'post-save page never exposes replacement credential');
    $config=new Novikov\Integrations\Config($socketCheck);
    putenv('INTEGRATION_ENCRYPTION_KEY='.str_repeat('1',64));
    httpCheck($config->get('SIGNING_SERVICE_TOKEN')===$secret,'HTTP form persisted an authenticated encrypted override');
    [$status]=req('/integrations',$cookies,['csrf'=>csrf($body),'action'=>'integration_save','key'=>'SIGNING_SERVICE_TOKEN','value'=>'']);
    httpCheck($status===303&&$config->get('SIGNING_SERVICE_TOKEN')===$secret,'blank HTML replacement preserves current credential');
    [$status,$body]=req('/integrations',$cookies);
    [$status]=req('/integrations',$cookies,['csrf'=>csrf($body),'action'=>'integration_save','key'=>'MYSQL_PASSWORD','value'=>'must-not-save']);
    httpCheck($status===422,'database credential edit denied even for Super Admin');
    $other=[];login('fixture-reader@example.test',$other);
    [$status]=req('/integrations',$other);httpCheck($status===403,'ordinary administrator cannot read integration controls');
    [$status,$body]=req('/',$other);
    [$status]=req('/integrations',$other,['csrf'=>csrf($body),'action'=>'integration_save','key'=>'SIGNING_SERVICE_TOKEN','value'=>'must-not-save']);
    httpCheck($status===403&&$config->get('SIGNING_SERVICE_TOKEN')===$secret,'ordinary administrator cannot write integration controls');
    echo "Passed $checks authenticated loopback HTTP checks. No live credentials or database used.\n";
}finally {proc_terminate($server);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($server);}
