<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Panel;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Helper\Trace;
use PHPForge\Debug\Storage\{HydrationException, RequestSummary};
use PHPForge\Debug\Toolbar\ToolbarItem;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use PHPForge\Debug\Panel\Console\{ConsoleRenderer, ConsoleSnapshot};
use Yii3\Debug\Panel\ConsolePanel;
use Yii3\Debug\Tests\Support\HelperFactory;

use function array_map;

/**
 * Unit tests for {@see ConsolePanel} covering its identity, the detail view read from the capture summary, the toolbar
 * metric, and payload hydration.
 */
#[Group('console')]
#[Group('panel')]
final class ConsolePanelTest extends TestCase
{
    public function testHasContentOnlyForACapturedConsoleRun(): void
    {
        $panel = new ConsolePanel(Trace::create());

        self::assertSame(
            [
                true,
                false,
            ],
            [
                $panel->hasContent(self::snapshot(0)->jsonSerialize()),
                $panel->hasContent([]),
            ],
            'Only a capture carrying the payload must be listed.',
        );
    }

    public function testPanelIdentityMatchesConsoleCollector(): void
    {
        $panel = new ConsolePanel(Trace::create());

        self::assertSame(
            [
                'console',
                'Console',
                'code',
            ],
            [
                $panel->id(),
                $panel->name(),
                $panel->icon(),
            ],
            'Panel must pair with the console collector under the Console title.',
        );
    }

    public function testRenderReadsTheReadoutsFromTheCaptureSummary(): void
    {
        $snapshot = self::snapshot(0);

        $summary = RequestSummary::create('request-1')
            ->withRequest('yii app:greet Ann', 'CONSOLE', 'deploy', 1700000000.0)
            ->withProfiling(0.05, 2097152);

        $trace = Trace::create()->withTemplate('{text}');

        self::assertSame(
            ConsoleRenderer::render($snapshot, $summary, $trace->render(...)),
            (new ConsolePanel($trace))->render(
                HelperFactory::createPanelRenderInput($snapshot->jsonSerialize(), null, $summary),
            ),
            'Detail must carry the summary readouts.',
        );
    }

    public function testRenderUsesTheConfiguredTraceRenderer(): void
    {
        $html = (new ConsolePanel(Trace::create()->withTemplate('at {text}')))->render(
            HelperFactory::createPanelRenderInput(
                self::snapshot(1, new RuntimeException('Import failed.'))->jsonSerialize(),
            ),
        );

        self::assertStringContainsString(
            '<code>at ' . __FILE__ . ':',
            $html,
            'Thrown-at location must go through the configured trace renderer.',
        );
    }

    public function testThrowHydrationExceptionWhenRenderReceivesMalformedPayload(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionMessage(
            "Invalid debug snapshot value at '\$.panels.console.commandLine': expected a required field.",
        );

        (new ConsolePanel(Trace::create()))->render(HelperFactory::createPanelRenderInput(['command' => 'app:greet']));
    }

    public function testThrowHydrationExceptionWhenToolbarItemsReceiveMalformedPayload(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionMessage(
            "Invalid debug snapshot value at '\$.panels.console.command': expected a required field.",
        );

        (new ConsolePanel(Trace::create()))->toolbarItems([]);
    }

    public function testToolbarReportsTheExitCode(): void
    {
        $items = (new ConsolePanel(Trace::create()))->toolbarItems(self::snapshot(3)->jsonSerialize());

        self::assertSame(
            [
                [
                    'value' => '3',
                    'status' => 'default',
                    'title' => 'Exit code',
                ],
            ],
            array_map(static fn(ToolbarItem $item): array => $item->jsonSerialize(), $items),
            'Toolbar must report the exit code.',
        );
    }

    private static function snapshot(int $exitCode, RuntimeException|null $exception = null): ConsoleSnapshot
    {
        return ConsoleSnapshot::fromArray(
            ConsoleSnapshot::capture(
                'app:greet',
                'yii app:greet Ann',
                'App\\Command\\GreetCommand',
                ['name' => 'Ann'],
                [],
                $exitCode,
                $exception,
                '/app',
                new CapturePolicy(),
            )->jsonSerialize(),
        );
    }
}
