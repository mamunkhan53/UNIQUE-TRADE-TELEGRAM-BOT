<?php
declare(strict_types=1);
namespace Novikov\Admin;

use PDO;
use DomainException;
use Novikov\Blockchain\{Asset,Rpc,DepositMonitor};
use Novikov\Integrations\{Config,Vault};

final class Integrations
{
    private Config $config;
    public function __construct(private PDO $db,private array $admin)
    {
        if(($admin['role']??'')!=='super_admin')throw new DomainException('Only Super Admin may access integration settings.');
        $this->config=new Config($db);
    }

    public function data(): array
    {
        $issues=[];$state=['deposits_enabled'=>0,'scan_cursor'=>null,'required_confirmations'=>15,'validated_at'=>null,'scheduler_seen_at'=>null];
        $asset=null;$valid=false;
        try {
            $asset=Asset::active($this->db);$state=$asset->state($this->db);
            try {$valid=$state['validated_fingerprint']!==null&&hash_equals($state['validated_fingerprint'],$asset->fingerprint($this->db));}
            catch(\Throwable){$issues[]='Configure two independent public HTTPS RPC providers for the selected network.';}
        }catch(\Throwable){$issues[]='Selected token/network profile is not initialized. Apply the reviewed upgrade, configure the token, then validate the network.';}
        $scheduler=false;
        try {$scheduler=$this->config->get('DEPOSIT_JOB_TOKEN')!=='';}catch(\Throwable){$issues[]='Encrypted scheduler configuration is unavailable.';}
        $observed=!empty($state['scheduler_seen_at'])&&strtotime($state['scheduler_seen_at'].' UTC')>=time()-600;
        if(!$valid)$issues[]='RPC network, token code/decimals and canonical block agreement have not been validated for the current configuration.';
        if($state['scan_cursor']===null)$issues[]='Set an audited starting block for this network; never advance past unscanned deposits.';
        if($asset) {
            if($this->config->migrated()){$q=$this->db->prepare('SELECT COUNT(*) FROM deposit_addresses WHERE chain_id=? AND token_contract=?');$q->execute([$asset->chainId,$asset->contract]);if(!(int)$q->fetchColumn())$issues[]='No explicitly reviewed custody address exists in this asset assignment pool.';}
        }
        if($asset?->chainId===56) {
            if(!$scheduler)$issues[]='Configure a dedicated deposit scheduler authorization token.';
            if(!$observed)$issues[]='An authenticated scheduler heartbeat is missing or older than 10 minutes.';
            $issues[]='Real-USDT acceptance has not been established by these configuration checks; operator transfer evidence is still required.';
        }
        if(!Vault::ready())$issues[]='An independent server encryption key is required before dashboard overrides can be saved.';
        return [
            'title'=>'Integrations & deposit readiness','migration_ready'=>$this->config->migrated(),'encryption_ready'=>Vault::ready(),
            'integration_fields'=>$this->config->fields(),
            'network'=>['chain_id'=>$asset?->chainId??97,'label'=>$asset?->label()??'Unconfigured BSC asset','token_contract'=>$asset?->contract??'',
                'explorer'=>$asset?->explorer()??'','namespace'=>$asset?->prefix()?:'Historical testnet ledger (chain 97)'],
            'asset_state'=>['enabled'=>(bool)$state['deposits_enabled'],'cursor'=>$state['scan_cursor'],'confirmations'=>$state['required_confirmations']],
            'readiness'=>['issues'=>$issues,'validated_at'=>$state['validated_at'],'valid'=>$valid,'scheduler_configured'=>$scheduler,'scheduler_observed'=>$observed],
        ];
    }

    public function mutate(array $input): void
    {
        // Do not accept arbitrary keys, environment names, nested arrays or unbounded values.
        foreach($input as $key=>$value)if(!is_string($value)||strlen($value)>4096)throw new DomainException('Invalid integration form input.');
        $action=$input['action']??'';$actor=(int)$this->admin['id'];
        if($action==='integration_save'){$this->config->save($input['key']??'',$input['value']??'',$actor);return;}
        if($action==='integration_reset'){$this->config->reset($input['key']??'',$actor);return;}
        if($action==='network_select'){$this->config->save('ACTIVE_BSC_CHAIN',$input['chain_id']??'',$actor);return;}
        if(!$this->config->migrated())throw new DomainException('Apply the explicit network isolation upgrade first.');
        $asset=Asset::active($this->db);
        if($action==='network_validate'){$this->validateNetwork($asset);return;}
        if($action==='deposit_policy_save'){$this->policy($asset,$input);return;}
        if($action==='monitor_run') {
            $result=(new DepositMonitor($this->db))->run($asset,2,20,false);
            $this->config->audit($actor,'deposit_monitor_run','Operator-triggered bounded '.$asset->chainId.' scan. Status: '.$result['status']);return;
        }
        if($action==='telegram_register') {
            $url=Config::validate('TELEGRAM_WEBHOOK_URL',$this->config->get('TELEGRAM_WEBHOOK_URL'));
            $secret=$this->config->get('TELEGRAM_WEBHOOK_SECRET');\Novikov\Telegram\Update::authenticate($secret,$secret);
            $result=(new \Novikov\Telegram\Client($this->config->get('TELEGRAM_BOT_TOKEN')))->call('setWebhook',
                ['url'=>$url,'secret_token'=>$secret,'allowed_updates'=>['message','callback_query'],'drop_pending_updates'=>false]);
            if($result['state']!=='sent')throw new DomainException('Telegram registration was not confirmed. Check configured token, webhook URL and secret; pending updates were preserved.');
            $this->config->audit($actor,'telegram_registration','Telegram accepted webhook registration; message delivery must be verified separately.');return;
        }
        throw new DomainException('Unsupported integration action.');
    }

    /** Trusted operator CLI can validate an inactive profile without selecting or enabling it. */
    public function validateNetwork(Asset $asset): void
    {
        try {
            [$a,$b]=$asset->endpoints($this->db);$fingerprint=$asset->fingerprint($this->db);
            $deadline=microtime(true)+20;$a=new Rpc($a,$asset->chainId,null,$deadline);$b=new Rpc($b,$asset->chainId,null,$deadline);
            $a->chain();$b->chain();
            $height=min(Rpc::integer($a->call('eth_blockNumber')),Rpc::integer($b->call('eth_blockNumber')))-30;
            if($height<1)throw new DomainException('RPC chain is not ready.');
            $tag='0x'.dechex($height);$first=$a->call('eth_getBlockByNumber',[$tag,false]);$second=$b->call('eth_getBlockByNumber',[$tag,false]);
            if(!is_array($first)||!is_array($second)||!preg_match('/^0x[a-fA-F0-9]{64}$/D',$first['hash']??'')
                ||($first['hash']??null)!==($second['hash']??null)||($first['number']??null)!==$tag||($second['number']??null)!==$tag)
                throw new DomainException('Independent providers do not agree on a canonical block.');
            $codes=[];
            foreach([$a,$b] as $rpc) {
                $code=$rpc->call('eth_getCode',[$asset->contract,$tag]);
                if(!is_string($code)||!preg_match('/^0x(?:[a-fA-F0-9]{2})+$/D',$code)
                    ||Rpc::integer($rpc->call('eth_call',[['to'=>$asset->contract,'data'=>'0x313ce567'],$tag]))!==18)
                    throw new DomainException('Selected token must have contract code and exactly 18 decimals on both providers.');
                $codes[]=$code;
                if(!is_array($rpc->call('eth_getLogs',[['address'=>$asset->contract,'fromBlock'=>$tag,'toBlock'=>$tag,'topics'=>[Rpc::TRANSFER]]])))
                    throw new DomainException('Provider does not support required transfer log queries.');
            }
            if($codes[0]!==$codes[1])throw new DomainException('Independent providers disagree on token code.');
            $this->db->prepare('INSERT INTO finance_assets(chain_id,token_contract,validated_fingerprint,validated_at) VALUES (?,?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE validated_fingerprint=VALUES(validated_fingerprint),validated_at=VALUES(validated_at)')
                ->execute([$asset->chainId,$asset->contract,$fingerprint]);
            $this->config->audit((int)$this->admin['id'],'network_validated','Chain '.$asset->chainId.' provider agreement and token code/18 decimals verified. This is not real-deposit acceptance.');
        }catch(DomainException $e){throw $e;}catch(\Novikov\Blockchain\RpcFailure $e){throw new DomainException($e->getMessage());}catch(\Throwable){throw new DomainException('Network validation failed closed. Check independent RPC availability, correct chain, token code, decimals and log/block access. Endpoint credentials are withheld.');}
    }

    private function policy(Asset $asset,array $input): void
    {
        $confirm=filter_var($input['confirmations']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>15,'max_range'=>100000]]);
        $cursor=filter_var($input['scan_cursor']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $enabled=$input['enabled']??'0';
        if($confirm===false||$cursor===false||!in_array($enabled,['0','1'],true))throw new DomainException('Use at least 15 confirmations, a positive starting block and a valid intake selection.');
        $lock='novikov:job:'.$asset->jobName();$q=$this->db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);
        if(!$q->fetchColumn())throw new DomainException('The asset monitor is running. Retry the policy change after it completes.');
        try {
            $state=$asset->state($this->db);
            if($state['scan_cursor']!==null&&$cursor>(int)$state['scan_cursor'])throw new DomainException('Skipping unscanned blocks is forbidden. The monitor advances the cursor; an operator may only rewind it safely.');
            if($enabled==='1') {
                if(!$state['validated_fingerprint']||!hash_equals($state['validated_fingerprint'],$asset->fingerprint($this->db)))throw new DomainException('Validate the current network configuration before enabling deposits.');
                $q=$this->db->prepare('SELECT COUNT(*) FROM deposit_addresses WHERE chain_id=? AND token_contract=?');$q->execute([$asset->chainId,$asset->contract]);
                if(!(int)$q->fetchColumn())throw new DomainException('Import an independently reviewed custody address for this asset before enabling deposits.');
                if($asset->chainId===56&&($this->config->get('DEPOSIT_JOB_TOKEN')===''||!$state['scheduler_seen_at']||strtotime($state['scheduler_seen_at'].' UTC')<time()-600))
                    throw new DomainException('Configure and observe the authenticated mainnet scheduler before enabling deposits.');
                [$url]=$asset->endpoints($this->db);$rpc=new Rpc($url,$asset->chainId);$rpc->chain();
                if($cursor>Rpc::integer($rpc->call('eth_blockNumber')))throw new DomainException('The scan start cannot be in the future.');
            }
            $this->db->beginTransaction();
            $this->db->prepare('UPDATE finance_assets SET deposits_enabled=?,required_confirmations=?,scan_cursor=? WHERE chain_id=? AND token_contract=?')
                ->execute([(int)$enabled,$confirm,$cursor,$asset->chainId,$asset->contract]);
            $this->config->audit((int)$this->admin['id'],'deposit_policy_changed','Chain '.$asset->chainId.' intake '.($enabled==='1'?'enabled':'disabled').'; confirmations '.$confirm.'; cursor '.$cursor.'.');
            $this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        finally{$this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
    }
}
