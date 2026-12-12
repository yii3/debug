<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Provider;

/**
 * Data provider for {@see \Yii3\Debug\Tests\Console\CommandInvocationTest} test cases.
 */
final class CommandInvocationProvider
{
    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function commandLines(): iterable
    {
        yield 'argument default' => [
            ['app:greet'],
            'yii app:greet World',
        ];
        yield 'argument' => [
            [
                'app:greet',
                'Ann',
            ],
            'yii app:greet Ann',
        ];
        yield 'array argument' => [
            [
                'app:greet',
                'Ann',
                'x',
                'y z',
            ],
            "yii app:greet Ann x 'y z'",
        ];
        yield 'quoted argument' => [
            [
                'app:greet',
                "it's",
            ],
            "yii app:greet 'it'\\''s'",
        ];
        yield 'empty argument' => [
            [
                'app:greet',
                '',
            ],
            "yii app:greet ''",
        ];
        yield 'argument after separator' => [
            [
                'app:greet',
                '--',
                '--secret=x',
            ],
            'yii app:greet --secret=x',
        ];
        yield 'secret assignment' => [
            [
                'app:greet',
                '--secret=hunter2',
            ],
            'yii app:greet World --secret=[redacted]',
        ];
        yield 'secret value token' => [
            [
                'app:greet',
                '--secret',
                'hunter2',
            ],
            'yii app:greet World --secret=[redacted]',
        ];
        yield 'secret shortcut' => [
            [
                'app:greet',
                '-shunter2',
            ],
            'yii app:greet World --secret=[redacted]',
        ];
        yield 'secret second shortcut' => [
            [
                'app:greet',
                '-p',
                'hunter2',
            ],
            'yii app:greet World --secret=[redacted]',
        ];
        yield 'array option' => [
            [
                'app:greet',
                '--tag=a',
                '--tag=b c',
            ],
            "yii app:greet World --tag=a --tag='b c'",
        ];
        yield 'flag' => [
            [
                'app:greet',
                '--color',
            ],
            'yii app:greet World --color',
        ];
        yield 'negated flag' => [
            [
                'app:greet',
                '--no-color',
            ],
            'yii app:greet World --no-color',
        ];
        yield 'optional value omitted' => [
            [
                'app:greet',
                '--format',
            ],
            'yii app:greet World --format',
        ];
        yield 'shortcut value' => [
            [
                'app:greet',
                '-t',
                '3',
            ],
            'yii app:greet World --times=3',
        ];
        yield 'application option' => [
            [
                'app:greet',
                '-vv',
            ],
            'yii app:greet World --verbose',
        ];
        yield 'combined flags' => [
            [
                'app:greet',
                '-nv',
            ],
            'yii app:greet World --verbose --no-interaction',
        ];
        yield 'combined value shortcut' => [
            [
                'app:greet',
                '-vt3',
            ],
            'yii app:greet World --times=3 --verbose',
        ];
        yield 'combined default value' => [
            [
                'app:greet',
                '-vt1',
            ],
            'yii app:greet World --times=1 --verbose',
        ];
        yield 'repeated combined flag' => [
            [
                'app:greet',
                '-vvt3',
            ],
            'yii app:greet World --times=3 --verbose',
        ];
        yield 'combined secret shortcut' => [
            [
                'app:greet',
                '-vshunter2',
            ],
            'yii app:greet World --secret=[redacted] --verbose',
        ];
        yield 'value shortcut keeps the rest' => [
            [
                'app:greet',
                '-tv',
            ],
            'yii app:greet World --times=v',
        ];
        yield 'shortcuts after separator' => [
            [
                'app:greet',
                '--',
                '-vt3',
            ],
            'yii app:greet -vt3',
        ];
    }
}
