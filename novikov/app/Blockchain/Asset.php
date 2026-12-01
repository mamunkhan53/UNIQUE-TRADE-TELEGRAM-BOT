<?php
declare(strict_types=1);
namespace Novikov\Blockchain;

use PDO;
use DomainException;
use Novikov\Integrations\Config;

/** An immutable network/token snapshot, not a mutable global currency selector. */
final class Asset
{
    public const MAINNET_USDT='0x55d398326f99059ff775485246999027b3197955';

    public function __construct(
        public readonly int $chainId,
        public readonly string $contract,
        public readonly bool $legacy = false,
    ) {
        if(!in_array($chainId,[56,97],true) || Rpc::address($contract)!==$contract
            || ($chainId===56 && $contract!==self::MAINNET_USDT) || ($legacy && $chainId!==97)) {
            throw new DomainException('Unsupported network or token configuration.');
        }
    }

    public static function active(PDO $db): self
    {
        $config=new Config($db);
        $chain=$config->get('ACTIVE_BSC_CHAIN');
        if(!in_array($chain,['56','97'],true))throw new DomainException('Select a supported BSC network.');
        return self::forChain($db,(int)$chain);
    }

    public static function forChain(PDO $db,int $chain): self
    {
        $config=new Config($db);
        if(!in_array($chain,[56,97],true))throw new DomainException('Unsupported BSC network.');
        $contract=Rpc::address($config->get($chain===56?'BSC_MAINNET_TOKEN_CONTRACT':'BSC_TEST_TOKEN_CONTRACT'));
        $legacy=false;
        if($config->migrated()) {
            $q=$db->prepare('SELECT legacy_marker FROM finance_assets WHERE chain_id=? AND token_contract=?');
            $q->execute([$chain,$contract]);$legacy=(int)$q->fetchColumn()===1;
        } elseif($chain===97) $legacy=true;
        return new self($chain,$contract,$legacy);
    }

    public static function legacy(PDO $db): self
    {
        $config=new Config($db);
        if($config->migrated()) {
            $row=$db->query('SELECT token_contract FROM finance_assets WHERE legacy_marker=1')->fetch();
            if(!$row)throw new DomainException('Legacy testnet asset binding is missing.');
            return new self(97,$row['token_contract'],true);
        }
        return new self(97,Rpc::address(getenv('BSC_TEST_TOKEN_CONTRACT')?:''),true);
    }

    public function prefix(): string { return $this->legacy?'':"bsc:{$this->chainId}:{$this->contract}:"; }
    public function accountCode(string $code): string { return $this->prefix().$code; }
    public function label(): string { return $this->chainId===56?'BSC mainnet (real BEP-20 USDT)':'BSC testnet (valueless test token)'; }
    public function explorer(): string { return $this->chainId===56?'https://bscscan.com':'https://testnet.bscscan.com'; }
    public function jobName(): string { return 'deposit_monitor:'.$this->chainId.':'.substr(hash('sha256',$this->contract),0,12); }
    public function key(string $event): string { return "bsc:{$this->chainId}:{$this->contract}:".$event; }

    public function endpoints(PDO $db): array
    {
        $c=new Config($db);$p=$this->chainId===56?'BSC_MAINNET_':'BSC_TEST_';
        $first=$c->get($p.'RPC_URL');$second=$c->get($p.'RPC_VERIFY_URL');
        if(!Config::publicHttps($first)||!Config::publicHttps($second)
            || strtolower((string)parse_url($first,PHP_URL_HOST))===strtolower((string)parse_url($second,PHP_URL_HOST))) {
            throw new DomainException('Configure two independently operated public HTTPS RPC providers for the selected network.');
        }
        return [$first,$second];
    }

    public function fingerprint(PDO $db): string
    {
        return hash('sha256',json_encode([$this->chainId,$this->contract,$this->endpoints($db)],JSON_THROW_ON_ERROR));
    }

    public function state(PDO $db): array
    {
        if(!(new Config($db))->migrated())throw new DomainException('The reviewed network schema upgrade has not been applied.');
        $q=$db->prepare('SELECT * FROM finance_assets WHERE chain_id=? AND token_contract=?');
        $q->execute([$this->chainId,$this->contract]);$row=$q->fetch();
        if(!$row)throw new DomainException('Initialize the selected network asset before using deposits.');
        return $row;
    }

    public function enabled(PDO $db): void
    {
        $state=$this->state($db);
        if(!(bool)$state['deposits_enabled'])throw new DomainException('Deposits are disabled for the selected network asset.');
        if($this->chainId===56) {
            if(!$state['validated_at'] || !hash_equals((string)$state['validated_fingerprint'],$this->fingerprint($db)))
                throw new DomainException('Mainnet RPC and token readiness must be validated after configuration changes.');
            if(!$state['scheduler_seen_at'] || strtotime($state['scheduler_seen_at'].' UTC')<time()-600)
                throw new DomainException('Mainnet deposit scheduler heartbeat is missing or stale; monitoring must be configured before accepting deposits.');
        }
    }
}
