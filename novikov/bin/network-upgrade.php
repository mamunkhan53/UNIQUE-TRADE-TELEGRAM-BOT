<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

// No credentials on the command line. Schema credentials are used only here,
// never persisted, logged, or offered through administrator settings.
try {
    if(!in_array($argv[1]??'',['--apply','--rollback'],true)) {
        echo "Explicit network isolation upgrade. Back up the current database and pause deposit jobs first.\n";
        echo "Run with --apply to seal the current BSC_TEST_TOKEN_CONTRACT as legacy test data and add network metadata.\n";
        echo "Run with --rollback only before new-asset activity and after resetting overrides. Refuses unsafe downgrade.\n";
        exit;
    }
    $schemaUser=getenv('MYSQL_SCHEMA_USER')?:getenv('MYSQL_USER');
    $schemaPassword=getenv('MYSQL_SCHEMA_PASSWORD')?:getenv('MYSQL_PASSWORD');
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
    if(getenv('MYSQL_SSL_CA')){$options[PDO::MYSQL_ATTR_SSL_CA]=getenv('MYSQL_SSL_CA');$options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]=true;}
    $dsn=getenv('MYSQL_DSN')?:'';
    if(!str_starts_with($dsn,'mysql:'))throw new RuntimeException('MySQL DSN required.');
    $db=new PDO($dsn,$schemaUser,$schemaPassword,$options);$db->exec("SET time_zone='+00:00'");
    $upgrade=new Novikov\Integrations\SchemaUpgrade($db);
    if($argv[1]==='--rollback'){$upgrade->rollback();echo "Guarded downgrade completed; no historical financial data was discarded.\n";}
    else echo json_encode($upgrade->apply(getenv('BSC_TEST_TOKEN_CONTRACT')?:''),JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){
    $detail=$e instanceof DomainException?$e->getMessage():get_class($e);
    if($e instanceof PDOException)$detail.=' SQLSTATE '.preg_replace('/[^A-Z0-9]/','',(string)($e->errorInfo[0]??$e->getCode())).' driver code '.(int)($e->errorInfo[1]??0);
    fwrite(STDERR,'Network upgrade stopped: '.$detail.". DDL may have committed additive steps; keep jobs paused and retry with the same legacy token after reviewing permissions/backup. No old migration or seed runner was invoked.\n");exit(1);
}
