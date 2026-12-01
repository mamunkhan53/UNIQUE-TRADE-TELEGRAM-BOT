<?php
declare(strict_types=1);
namespace Novikov\Integrations;

use RuntimeException;

final class PublicHttps
{
    /** Resolve once, reject internal addresses, then pin cURL against DNS rebinding. */
    public static function options(string $url): array
    {
        if(!Config::publicHttps($url))throw new RuntimeException('A public HTTPS endpoint on port 443 is required.');
        $host=(string)parse_url($url,PHP_URL_HOST);
        $records=@dns_get_record($host,DNS_A|DNS_AAAA);
        if(!$records)throw new RuntimeException('Integration endpoint DNS is unavailable.');
        $ips=[];
        foreach($records as $record) {
            $ip=$record['ip']??$record['ipv6']??null;
            if($ip===null)continue;
            if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE))
                throw new RuntimeException('Integration endpoints must not resolve to private or reserved networks.');
            $ips[]=$ip;
        }
        if(!$ips)throw new RuntimeException('Integration endpoint has no public address.');
        usort($ips,static fn($a,$b)=>str_contains($a,':')<=>str_contains($b,':'));
        $ip=str_contains($ips[0],':')?'['.$ips[0].']':$ips[0];
        return [CURLOPT_RESOLVE=>[$host.':443:'.$ip],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS];
    }
}
