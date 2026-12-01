<?php
declare(strict_types=1);
namespace Novikov\Blockchain;
use RuntimeException;

final class Rpc
{
    public const TRANSFER='0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
    public function __construct(private string $url, private int $expectedChain=97, private ?\Closure $transport=null, private ?float $deadline=null)
    {
        if (!\Novikov\Integrations\Config::publicHttps($url) || !in_array($expectedChain,[56,97],true)) throw new RuntimeException('Public HTTPS BSC RPC and supported network configuration required.');
    }
    public function call(string $method,array $params=[]): mixed
    {
        if($this->deadline!==null && microtime(true)>=$this->deadline)throw new RuntimeException('Bounded blockchain request deadline reached; retry from the saved cursor.');
        // Trusted test transport only; not configurable by HTTP or environment.
        if($this->transport!==null)return ($this->transport)($method,$params);
        $timeout=$this->deadline===null?8:max(1,min(8,(int)ceil($this->deadline-microtime(true))));
        $curl=curl_init($this->url);
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>$params],JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>min(3,$timeout),CURLOPT_TIMEOUT=>$timeout]
            + \Novikov\Integrations\PublicHttps::options($this->url));
        $body=curl_exec($curl); $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE); curl_close($curl);
        if($body===false || $status!==200)throw new RpcFailure($method,$status);
        $result=json_decode($body,true,64,JSON_THROW_ON_ERROR);
        if(is_array($result)&&isset($result['error']))throw new RpcFailure($method,(int)($result['error']['code']??0));
        if (!is_array($result) || ($result['id']??null)!==1 || !array_key_exists('result',$result)) throw new RuntimeException('Invalid RPC response.');
        return $result['result'];
    }
    public function chain(): int
    {
        $id=self::integer($this->call('eth_chainId'));
        if ($id!==$this->expectedChain) throw new RuntimeException('RPC chain identity does not match the selected BSC network.');
        return $id;
    }
    public static function address(string $address): string
    {
        if(!preg_match('/^0x[a-fA-F0-9]{40}$/D',$address) || strtolower($address)==='0x'.str_repeat('0',40))throw new RuntimeException('Invalid BEP-20 address.');
        return strtolower($address);
    }
    public static function integer(mixed $hex): int
    {
        if(!is_string($hex) || !preg_match('/^0x[0-9a-fA-F]{1,64}$/D',$hex))throw new RuntimeException('Invalid blockchain integer.');
        $number=gmp_init(substr($hex,2),16);
        if(gmp_cmp($number,PHP_INT_MAX)>0)throw new RuntimeException('Blockchain integer overflow.');
        return (int)gmp_strval($number);
    }
    public static function tokenAmount(string $hex): string
    {
        if(!preg_match('/^0x[0-9a-fA-F]{64}$/D',$hex))throw new RuntimeException('Invalid token amount.');
        $amount=bcdiv(gmp_strval(gmp_init(substr($hex,2),16)),'1000000000000000000',18);
        return \Novikov\Finance\Amount::positive($amount);
    }
    public function transfer(string $hash,int $logIndex,string $contract,int $required): ?array
    {
        if(!preg_match('/^0x[a-fA-F0-9]{64}$/D',$hash) || $logIndex<0 || $required<15 || $required>100000)throw new RuntimeException('Invalid transaction verification parameters.');
        $this->chain(); $contract=self::address($contract);
        if($this->expectedChain===56 && $contract!==Asset::MAINNET_USDT)throw new RuntimeException('Only the allowlisted mainnet BEP-20 USDT contract is accepted.');
        $receipt=$this->call('eth_getTransactionReceipt',[$hash]); if($receipt===null)return null;
        if(!is_array($receipt) || strtolower($receipt['transactionHash']??'')!==strtolower($hash)
            || ($receipt['status']??'')!=='0x1')throw new RuntimeException('Transaction did not succeed.');
        $number=self::integer($receipt['blockNumber']??null);
        $block=$this->call('eth_getBlockByNumber',[$receipt['blockNumber'],false]);
        if(!is_array($block) || !preg_match('/^0x[a-fA-F0-9]{64}$/D',$receipt['blockHash']??'')
            || ($block['number']??null)!==$receipt['blockNumber']
            || ($block['hash']??null)!==$receipt['blockHash'])throw new RuntimeException('Transaction block is not canonical.');
        $code=$this->call('eth_getCode',[$contract,$receipt['blockNumber']]);
        if(!is_string($code) || !preg_match('/^0x(?:[a-fA-F0-9]{2})+$/D',$code)
            || self::integer($this->call('eth_call',[['to'=>$contract,'data'=>'0x313ce567'],$receipt['blockNumber']]))!==18)
            throw new RuntimeException('Verified token contract must have code and 18 decimal places.');
        $head=self::integer($this->call('eth_blockNumber'));
        $confirmations=max(0,$head-$number+1);
        if(!is_array($receipt['logs']??null))throw new RuntimeException('Invalid receipt logs.');
        foreach($receipt['logs'] as $log) {
            if(!is_array($log))throw new RuntimeException('Invalid receipt log.');
            if(self::integer($log['logIndex']??null)!==$logIndex)continue;
            if(strtolower($log['address']??'')!==$contract || ($log['removed']??false)
                || strtolower($log['transactionHash']??'')!==strtolower($hash)
                || ($log['blockHash']??null)!==$receipt['blockHash']
                || ($log['blockNumber']??null)!==$receipt['blockNumber']
                || strtolower($log['topics'][0]??'')!==self::TRANSFER || count($log['topics']??[])!==3
                || !preg_match('/^0x0{24}[a-fA-F0-9]{40}$/D',$log['topics'][2])
                || !preg_match('/^0x0{24}[a-fA-F0-9]{40}$/D',$log['topics'][1])) throw new RuntimeException('Invalid token transfer log.');
            if(strtolower($log['topics'][1])===strtolower($log['topics'][2]))throw new RuntimeException('A self-transfer does not increase deposit custody.');
            return ['chain_id'=>$this->expectedChain,'token_contract'=>$contract,'hash'=>strtolower($hash),'log_index'=>$logIndex,'to'=>self::address('0x'.substr($log['topics'][2],-40)),
                'from'=>self::address('0x'.substr($log['topics'][1],-40)),
                'amount'=>self::tokenAmount($log['data']),'block'=>$number,'block_hash'=>$block['hash'],
                'confirmations'=>$confirmations,'ready'=>$confirmations>=$required];
        }
        throw new RuntimeException('Token transfer log not found.');
    }
}
