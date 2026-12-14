<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Middleware;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Yii3\Debug\Middleware\ClientAddress;
use Yii3\Debug\Tests\Support\HelperFactory;
use Yiisoft\NetworkUtilities\IpRanges;

/**
 * Unit tests for {@see ClientAddress} reading the `REMOTE_ADDR` of a request and checking it against allowed ranges.
 */
#[Group('toolbar')]
final class ClientAddressTest extends TestCase
{
    public function testIsAllowedAcceptsOnlyAValidAddressWithinTheRanges(): void
    {
        $ranges = new IpRanges(['127.0.0.1', '::1']);

        self::assertSame(
            [
                true,
                true,
                false,
                false,
                false,
            ],
            [
                ClientAddress::isAllowed(self::request(['REMOTE_ADDR' => '127.0.0.1']), $ranges),
                ClientAddress::isAllowed(self::request(['REMOTE_ADDR' => '::1']), $ranges),
                ClientAddress::isAllowed(self::request(['REMOTE_ADDR' => '203.0.113.10']), $ranges),
                ClientAddress::isAllowed(self::request([]), $ranges),
                ClientAddress::isAllowed(self::request(['REMOTE_ADDR' => 'localhost']), $ranges),
            ],
            'Only an allowed, well-formed address must pass.',
        );
    }

    public function testIsAllowedDeniesEveryAddressForTheNegatedEmptyAllowlist(): void
    {
        $ranges = new IpRanges([IpRanges::NEGATION_CHARACTER . IpRanges::ANY]);

        self::assertSame(
            [
                false,
                false,
            ],
            [
                ClientAddress::isAllowed(self::request(['REMOTE_ADDR' => '127.0.0.1']), $ranges),
                ClientAddress::isAllowed(self::request(['REMOTE_ADDR' => '::1']), $ranges),
            ],
            'Negated ranges must deny loopback addresses.',
        );
    }

    public function testReadReturnsTheRemoteAddressOrAnEmptyString(): void
    {
        self::assertSame(
            [
                '192.0.2.10',
                '',
                '',
                '',
            ],
            [
                ClientAddress::read(self::request(['REMOTE_ADDR' => '192.0.2.10'])),
                ClientAddress::read(self::request([])),
                ClientAddress::read(self::request(['REMOTE_ADDR' => 'localhost'])),
                ClientAddress::read(self::request(['REMOTE_ADDR' => 2130706433])),
            ],
            'Only a valid IP string must be read.',
        );
    }

    /**
     * @param array<string, mixed> $serverParams Server parameters of the request.
     */
    private static function request(array $serverParams): ServerRequestInterface
    {
        return HelperFactory::createRequest('GET', '/debug', serverParams: $serverParams);
    }
}
