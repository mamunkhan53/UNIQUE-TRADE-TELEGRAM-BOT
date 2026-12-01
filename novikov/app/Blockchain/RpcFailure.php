<?php
declare(strict_types=1);
namespace Novikov\Blockchain;

/** Authored, nonsecret diagnostic: never contains URL, response body or parameters. */
final class RpcFailure extends \RuntimeException
{
    public function __construct(string $method,int $code)
    {
        $safe=preg_match('/^[A-Za-z_]{1,64}$/D',$method)?$method:'request';
        parent::__construct("Blockchain RPC operation $safe failed (provider/HTTP code $code). Check provider access to this method; endpoint credentials are withheld.");
    }
}
