<?php
declare(strict_types=1);
namespace Novikov\Blockchain;

use PDO;
use DomainException;
use Novikov\Integrations\Config;

final class DepositEndpoint
{
    public static function authenticated(PDO $db,string $header): bool
    {
        $secret=(new Config($db))->get('DEPOSIT_JOB_TOKEN');
        return strlen($secret)>=32 && str_starts_with($header,'Bearer ') && hash_equals($secret,substr($header,7));
    }

    public static function run(PDO $db,string $header): array
    {
        if(!self::authenticated($db,$header))throw new DomainException('Scheduler authentication failed.');
        return (new DepositMonitor($db))->run(Asset::active($db),2,20,true);
    }
}
