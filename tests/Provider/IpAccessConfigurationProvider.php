<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Provider;

/**
 * Data provider for {@see \Yii3\Debug\Tests\Config\IpAccessConfigurationTest} test cases.
 */
final class IpAccessConfigurationProvider
{
    /**
     * @return iterable<string, array{array{allowedIPs?: list<string>}, string, bool}>
     */
    public static function allowlists(): iterable
    {
        yield 'CIDR allows an address in range' => [['allowedIPs' => ['192.0.2.0/24']], '192.0.2.10', true];
        yield 'CIDR denies an out-of-range address' => [['allowedIPs' => ['192.0.2.0/24']], '198.51.100.10', false];
        yield 'default allows IPv4 loopback' => [[], '127.0.0.1', true];
        yield 'default allows IPv6 loopback' => [[], '::1', true];
        yield 'default denies remote clients' => [[], '192.0.2.10', false];
        yield 'empty list denies IPv4 loopback' => [['allowedIPs' => []], '127.0.0.1', false];
        yield 'empty list denies IPv6 loopback' => [['allowedIPs' => []], '::1', false];
        yield 'empty list denies remote IPv4' => [['allowedIPs' => []], '192.0.2.10', false];
        yield 'empty list denies remote IPv6' => [['allowedIPs' => []], '2001:db8::1', false];
        yield 'exact IP allows a match' => [['allowedIPs' => ['192.0.2.10']], '192.0.2.10', true];
        yield 'exact IP excludes loopback' => [['allowedIPs' => ['192.0.2.10']], '127.0.0.1', false];
    }
}
