<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try {
    $address=\Novikov\Blockchain\Rpc::address($argv[1]??'');$reference=$argv[2]??'';
    $chain=97;
    foreach(array_slice($argv,3) as $option)if(preg_match('/^--chain=(56|97)$/D',$option,$m))$chain=(int)$m[1];
    $db=\Novikov\Database::connect();$asset=\Novikov\Blockchain\Asset::forChain($db,$chain);$asset->state($db);
    $config=new \Novikov\Integrations\Config($db);
    $reserve=$chain===56?$config->get('BSC_MAINNET_RESERVE_ADDRESS'):(getenv('BSC_RESERVE_ADDRESS')?:'');
    $payout=$chain===56?$config->get('BSC_MAINNET_PAYOUT_ADDRESS'):(getenv('BSC_PAYOUT_ADDRESS')?:'');
    if(in_array($address,array_map('strtolower',[$reserve,$payout]),true))throw new RuntimeException('Treasury/payout address cannot be assigned to a customer.');
    if($chain===56) {
        if(!in_array('--approved-mainnet-custody',$argv,true))throw new RuntimeException('Explicit independent mainnet custody approval required.');
        $q=$db->prepare('SELECT COUNT(*) FROM deposit_addresses WHERE address=? AND chain_id=97');$q->execute([$address]);
        if((int)$q->fetchColumn()>0)throw new RuntimeException('Use a separately reviewed mainnet custody address, not an existing testnet pool address.');
    }
    if(!$reference || strlen($reference)>191)throw new RuntimeException('Custody reference required.');
    $db->prepare('INSERT INTO deposit_addresses(address,custody_reference,chain_id,token_contract) VALUES (?,?,?,?)')->execute([$address,$chain.':'.$reference,$chain,$asset->contract]);
    echo "Reviewed custody address added to ".$asset->label()." assignment pool. No private key accepted. This does not validate real deposit acceptance.\n";
}catch(Throwable){fwrite(STDERR,"Address import failed. Use a verified custodian-controlled address and unique custody reference.\n");exit(1);}
