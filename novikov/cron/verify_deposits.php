<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try {
    $options=getopt('',['passes:','seconds:','chain:','scheduler']);
    $db=\Novikov\Database::connect();
    $asset=isset($options['chain'])?\Novikov\Blockchain\Asset::forChain($db,(int)$options['chain']):\Novikov\Blockchain\Asset::active($db);
    $result=(new \Novikov\Blockchain\DepositMonitor($db))->run($asset,(int)($options['passes']??2),(int)($options['seconds']??20),isset($options['scheduler']));
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){
    // Only explicitly authored domain errors are safe to show to an operator.
    fwrite(STDERR,$e instanceof DomainException?$e->getMessage()."\n":"Deposit monitor failed closed; inspect readiness, RPC availability and the saved network job status. Sensitive details withheld.\n");exit(1);
}
