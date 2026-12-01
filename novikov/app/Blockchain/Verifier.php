<?php
declare(strict_types=1);
namespace Novikov\Blockchain;
use RuntimeException;

final class Verifier
{
    public function __construct(private ?\PDO $db=null, private ?Asset $asset=null, private ?\Closure $rpcFactory=null, private ?float $deadline=null) {}

    public function verify(string $hash,int $index,int $confirmations): ?array
    {
        if($this->db!==null) {
            $asset=$this->asset??Asset::active($this->db);
            [$first,$second]=$asset->endpoints($this->db);
        } else {
            // Compatibility for legacy testnet-only callers; never selects mainnet implicitly.
            $asset=new Asset(97,Rpc::address(getenv('BSC_TEST_TOKEN_CONTRACT')?:''),true);
            $first=getenv('BSC_RPC_URL')?:'';$second=getenv('BSC_RPC_VERIFY_URL')?:'';
        }
        if(!$second || strtolower((string)parse_url($first,PHP_URL_HOST))===strtolower((string)parse_url($second,PHP_URL_HOST)))throw new RuntimeException('Two independently hosted BSC RPC providers are required.');
        $factory=$this->rpcFactory??fn($url,$chain)=>new Rpc($url,$chain,null,$this->deadline);
        $a=$factory($first,$asset->chainId)->transfer($hash,$index,$asset->contract,$confirmations);
        $b=$factory($second,$asset->chainId)->transfer($hash,$index,$asset->contract,$confirmations);
        if($a===null || $b===null)return null;
        foreach(['chain_id','token_contract','hash','log_index','from','to','amount','block','block_hash'] as $key) if($a[$key]!==$b[$key])throw new RuntimeException('Independent RPC verification disagreed.');
        $a['confirmations']=min($a['confirmations'],$b['confirmations']);
        $a['ready']=$a['confirmations']>=$confirmations;
        return $a;
    }
}
