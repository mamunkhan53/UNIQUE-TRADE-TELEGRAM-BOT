<?php
declare(strict_types=1);
// Read-only public-provider capability probe, not an activation or custody test.
require dirname(__DIR__).'/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try {
    $urls=[getenv('BSC_MAINNET_RPC_URL')?:'',getenv('BSC_MAINNET_RPC_VERIFY_URL')?:''];
    if(in_array('',$urls,true)) {
        fwrite(STDERR,"Configure both mainnet RPC environment values before running this probe. For encrypted dashboard overrides use Validate network in Integration Settings.\n");
        exit(1);
    }
    if(strtolower((string)parse_url($urls[0],PHP_URL_HOST))===strtolower((string)parse_url($urls[1],PHP_URL_HOST)))throw new RuntimeException('Independent providers required.');
    $rpcs=array_map(fn($url)=>new Novikov\Blockchain\Rpc($url,56),$urls);
    $heads=[];
    foreach($rpcs as $rpc){$rpc->chain();$heads[]=Novikov\Blockchain\Rpc::integer($rpc->call('eth_blockNumber'));}
    $height=min($heads)-30;$tag='0x'.dechex($height);$proof=[];
    foreach($rpcs as $rpc) {
        $block=$rpc->call('eth_getBlockByNumber',[$tag,false]);
        $code=$rpc->call('eth_getCode',[Novikov\Blockchain\Asset::MAINNET_USDT,$tag]);
        $decimals=Novikov\Blockchain\Rpc::integer($rpc->call('eth_call',[['to'=>Novikov\Blockchain\Asset::MAINNET_USDT,'data'=>'0x313ce567'],$tag]));
        $logs=$rpc->call('eth_getLogs',[['address'=>Novikov\Blockchain\Asset::MAINNET_USDT,'fromBlock'=>$tag,'toBlock'=>$tag,'topics'=>[Novikov\Blockchain\Rpc::TRANSFER]]]);
        if(!is_array($block)||!preg_match('/^0x[a-fA-F0-9]{64}$/D',$block['hash']??'')||!is_string($code)||strlen($code)<4||$decimals!==18||!is_array($logs))throw new RuntimeException('Read-only provider capability check failed.');
        $proof[]=['block_hash'=>$block['hash'],'code_sha256'=>hash('sha256',$code),'decimals'=>$decimals,'logs_at_anchor'=>count($logs)];
    }
    if($proof[0]!==$proof[1])throw new RuntimeException('Independent provider proof disagreed.');
    echo json_encode(['purpose'=>'read-only public RPC capability check, not activation','chain_id'=>56,'token_contract'=>Novikov\Blockchain\Asset::MAINNET_USDT,
        'anchor_block'=>$height,'independent_agreement'=>true,'proof'=>$proof[0],'broadcasts'=>0],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,($e instanceof Novikov\Blockchain\RpcFailure?$e->getMessage():"Read-only mainnet provider probe failed.")." No application configuration, database or funds were changed.\n");exit(1);}
