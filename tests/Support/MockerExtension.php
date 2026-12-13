<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support;

use PHPUnit\Event\Test\{PreparationStarted, PreparationStartedSubscriber};
use PHPUnit\Event\TestSuite\{Started, StartedSubscriber};
use PHPUnit\Runner\Extension\{Extension, Facade, ParameterCollection};
use PHPUnit\TextUI\Configuration\Configuration;
use ReflectionClass;
use Xepozz\InternalMocker\{Mocker, MockerState};

/**
 * Replaces native functions in selected source namespaces for deterministic clock, environment, and file lock readings.
 */
final class MockerExtension implements Extension
{
    /**
     * Whether the function mocks were already loaded in this process.
     */
    private static bool $loaded = false;

    /**
     * Registers subscribers that initialize and reset native function mocks.
     *
     * @param Configuration $configuration PHPUnit configuration.
     * @param Facade $facade PHPUnit extension facade.
     * @param ParameterCollection $parameters Extension parameters.
     */
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers(
            new class implements StartedSubscriber {
                /**
                 * Loads function mocks when the test suite starts.
                 *
                 * @param Started $event Test suite event.
                 */
                public function notify(Started $event): void
                {
                    MockerExtension::load();
                }
            },
            new class implements PreparationStartedSubscriber {
                /**
                 * Resets function mocks before each test.
                 *
                 * @param PreparationStarted $event Test preparation event.
                 */
                public function notify(PreparationStarted $event): void
                {
                    MockerState::resetState();
                    MockerExtension::resetDefaults();
                }
            },
        );
    }

    /**
     * Loads native function stubs for selected source namespaces once per process.
     *
     * PHPUnit starts a test suite for every data-provided test as well, so loading again would save the conditions a
     * previous test left as the clean state every later test is reset to.
     */
    public static function load(): void
    {
        if (self::$loaded) {
            return;
        }

        self::$loaded = true;

        (new Mocker(stubPath: __DIR__ . '/mocker-stubs.php'))->load(
            [
                [
                    'namespace' => 'Yii3\\Debug\\Collector',
                    'name' => 'hrtime',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Console',
                    'name' => 'error_get_last',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Console',
                    'name' => 'function_exists',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Console',
                    'name' => 'getcwd',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Console',
                    'name' => 'posix_getpwuid',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Mail',
                    'name' => 'file_put_contents',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Mail',
                    'name' => 'flock',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Mail',
                    'name' => 'fopen',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Mail',
                    'name' => 'glob',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Mail',
                    'name' => 'mkdir',
                ],
                [
                    'namespace' => 'Yii3\\Debug\\Mail',
                    'name' => 'time',
                ],
            ],
        );

        MockerState::saveState();
    }

    /**
     * Clears mock defaults between tests.
     */
    public static function resetDefaults(): void
    {
        $defaults = (new ReflectionClass(MockerState::class))->getProperty('defaults');

        $defaults->setValue(null, []);
    }
}
