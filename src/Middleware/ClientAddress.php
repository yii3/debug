<?php

declare(strict_types=1);

namespace Yii3\Debug\Middleware;

use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\NetworkUtilities\{IpHelper, IpRanges};

use function is_string;

/**
 * Reads the client address of a request and checks it against the ranges allowed to reach the debugger.
 *
 * The address is the `REMOTE_ADDR` server parameter; forwarded headers are never read, so a client cannot claim an
 * allowed address through them.
 */
final class ClientAddress
{
    /**
     * Returns whether the client address of a request falls in the allowed ranges.
     *
     * @param ServerRequestInterface $request Request whose client address is checked.
     * @param IpRanges $allowedIpRanges Ranges allowed to reach the debugger.
     *
     * @return bool `true` when the request reports a valid IP address within `$allowedIpRanges`; `false` when the
     * address is missing, malformed, or outside the ranges.
     */
    public static function isAllowed(ServerRequestInterface $request, IpRanges $allowedIpRanges): bool
    {
        $clientIp = self::read($request);

        return $clientIp !== '' && $allowedIpRanges->isAllowed($clientIp);
    }

    /**
     * Reads the client address reported for a request.
     *
     * @param ServerRequestInterface $request Request whose client address is read.
     *
     * @return string Valid IP address from `REMOTE_ADDR`, or `''` when the server reported none or a malformed one.
     */
    public static function read(ServerRequestInterface $request): string
    {
        $clientIp = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return is_string($clientIp) && IpHelper::isIp($clientIp) ? $clientIp : '';
    }
}
