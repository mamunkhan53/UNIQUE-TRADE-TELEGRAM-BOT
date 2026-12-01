<?php
declare(strict_types=1);
namespace Novikov\Blockchain;

use PDO;
use DomainException;

final class DepositMonitor
{
    public function __construct(private PDO $db) {}

    public function run(Asset $asset,int $passes=2,int $seconds=20,bool $scheduler=false): array
    {
        $passes=max(1,min(10,$passes));$seconds=max(3,min(120,$seconds));$deadline=microtime(true)+$seconds;
        $name=$asset->jobName();$lock='novikov:job:'.$name;
        $q=$this->db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);
        if(!$q->fetchColumn())throw new DomainException('This network deposit monitor is already running.');
        try {
            $asset->state($this->db);
            if($scheduler)$this->db->prepare('UPDATE finance_assets SET scheduler_seen_at=UTC_TIMESTAMP(6) WHERE chain_id=? AND token_contract=?')->execute([$asset->chainId,$asset->contract]);
            $this->db->prepare("INSERT INTO job_runs(name,last_started_at,status,summary) VALUES (?,UTC_TIMESTAMP(6),'running','Bounded scan started') ON DUPLICATE KEY UPDATE last_started_at=UTC_TIMESTAMP(6),status='running',summary='Bounded scan started'")
                ->execute([$name]);
            $state=$asset->state($this->db);
            if(!(bool)$state['deposits_enabled']) {
                $result=['chain_id'=>$asset->chainId,'status'=>'disabled','scheduler_heartbeat'=>$scheduler,
                    'message'=>$scheduler?'Scheduler observed; deposits remain disabled. No balances were credited.':'Intake remains disabled. This manual run recorded no scheduler heartbeat and credited no balances.'];
            } else {
                $windows=[];
                for($n=0;$n<$passes && microtime(true)<$deadline-2;$n++) {
                    $window=(new Deposits($this->db,$asset,null,$deadline))->scanWindow();$windows[]=$window;
                    if($window['backlog_blocks']===0||$window['to']===null)break;
                }
                $result=['chain_id'=>$asset->chainId,'status'=>'ok','scheduler_heartbeat'=>$scheduler,'windows'=>$windows];
            }
            $summaryResult=$result;
            if(isset($result['windows'])) {
                $first=$result['windows'][0]??[];$last=$result['windows']?end($result['windows']):[];
                $summaryResult=['chain_id'=>$asset->chainId,'status'=>'ok','passes'=>count($result['windows']),
                    'from'=>$first['from']??null,'to'=>$last['to']??null,'next_cursor'=>$last['next_cursor']??null,'head'=>$last['head']??null,
                    'backlog_blocks'=>$last['backlog_blocks']??null,'credited'=>array_sum(array_column($result['windows'],'credited')),
                    'duplicates'=>array_sum(array_column($result['windows'],'duplicates')),'partial_window'=>$last['partial_window']??false];
            }
            $summary=json_encode($summaryResult,JSON_THROW_ON_ERROR);
            $this->db->prepare("UPDATE job_runs SET status='ok',last_succeeded_at=UTC_TIMESTAMP(6),summary=? WHERE name=?")->execute([mb_substr($summary,0,500),$name]);
            return $result;
        }catch(\Throwable $e) {
            if($this->db->inTransaction())$this->db->rollBack();
            $this->db->prepare("UPDATE job_runs SET status='failed',summary='Scan failed closed; saved cursor retained for retry. Check RPC, asset readiness and policy.' WHERE name=?")->execute([$name]);
            throw $e;
        }finally{$this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
    }
}
