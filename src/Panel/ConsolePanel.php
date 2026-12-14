<?php

declare(strict_types=1);

namespace Yii3\Debug\Panel;

use PHPForge\Debug\Helper\Trace;
use PHPForge\Debug\Storage\HydrationException;
use PHPForge\Debug\Toolbar\ToolbarItem;
use PHPForge\Debug\Panel\Console\{ConsoleMessage, ConsoleRenderer, ConsoleSnapshot};

/**
 * Renders a captured console run in the layout of the Request panel.
 *
 * Only captures written by {@see \Yii3\Debug\Console\ConsoleCapture} carry the payload, so the navigation entry appears
 * for console captures and stays hidden for HTTP requests. The overview reads the duration, the peak memory, the user,
 * and the start time from the summary of the capture.
 */
final readonly class ConsolePanel implements ToolbarPanelProviderInterface
{
    /**
     * Creates the Console panel with the renderer of the exception source locations.
     *
     * @param Trace $trace Configured renderer of the source frames the exception passed through.
     */
    public function __construct(private Trace $trace) {}

    /**
     * Reports whether the capture recorded a console run.
     *
     * @param array<string, mixed> $payload Serialized Console panel payload.
     *
     * @return bool `true` when the capture carried a console run; `false` otherwise.
     */
    public function hasContent(array $payload): bool
    {
        return $payload !== [];
    }

    /**
     * Returns the icon key shared with the Debug Core icon set.
     *
     * @return string Shared Debug Core icon key.
     */
    public function icon(): string
    {
        return ConsoleMessage::ICON->value;
    }

    /**
     * Returns the identifier associating the panel with its slice of the captured payload.
     *
     * @return string Stable panel identifier.
     */
    public function id(): string
    {
        return ConsoleMessage::ID->value;
    }

    /**
     * Returns the panel title shown in the debugger navigation.
     *
     * @return string Human-readable panel name.
     */
    public function name(): string
    {
        return ConsoleMessage::TITLE->value;
    }

    /**
     * Renders the overview of the console run followed by its exception, arguments, and options.
     *
     * @param PanelRenderInput $input Payload, request context, and request summary of the page being rendered.
     *
     * @throws HydrationException when the payload does not match the Console snapshot schema.
     *
     * @return string Rendered panel markup.
     */
    public function render(PanelRenderInput $input): string
    {
        return ConsoleRenderer::render(
            ConsoleSnapshot::fromArray($input->payload),
            $input->summary,
            $this->trace->render(...),
        );
    }

    /**
     * Builds the toolbar metric carrying the exit code.
     *
     * @param array<string, mixed> $payload Serialized Console panel payload.
     *
     * @throws HydrationException when the payload does not match the Console snapshot schema.
     *
     * @return list<ToolbarItem> One metric holding the exit code.
     */
    public function toolbarItems(array $payload): array
    {
        return [
            ToolbarItem::create((string) ConsoleSnapshot::fromArray($payload)->exitCode)
                ->withTitle(ConsoleMessage::EXIT_CODE->value),
        ];
    }
}
