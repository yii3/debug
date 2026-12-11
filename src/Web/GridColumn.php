<?php

declare(strict_types=1);

namespace Yii3\Debug\Web;

use Closure;
use PHPForge\Debug\View\Grid\SortHeader;
use Stringable;
use Yiisoft\Yii\DataView\GridView\Column\Base\DataContext;
use Yiisoft\Yii\DataView\GridView\Column\ColumnInterface;

/**
 * Represents a panel grid column with pre-rendered header and filter content and a per-row body-content callback.
 *
 * @template TRow of array|object
 */
final readonly class GridColumn implements ColumnInterface
{
    /**
     * Creates a grid-column definition from a header, a row-content callback, and presentation options.
     *
     * @param string|SortHeader $header Header cell HTML, already rendered and encoded by the caller, or the header
     * cell of a sortable column.
     * @param Closure(TRow, DataContext): string $content Builds the body cell content for one row.
     * @param string|Stringable|null $filter Filter cell content; `null` renders no filter cell at all, `''` renders an
     * empty cell that keeps the column class.
     * @param bool $encodeContent Whether the body content is plain text that the cell must encode.
     * @param string|null $class CSS class shared by the header, filter, and body cells, or `null` for none.
     * @param string|null $headerClass Extra CSS class for the header cell only, or `null` for none.
     * @param string|null $bodyClass Extra CSS class for the body cells only, or `null` for none.
     * @param string|null $headerStyle Inline style of the header cell, or `null` for none.
     * @param string|null $filterClass Extra CSS class for the filter cell only, or `null` for none.
     * @param string|null $filterStyle Inline style of the filter cell, or `null` for none.
     */
    public function __construct(
        public string|SortHeader $header,
        public Closure $content,
        public string|Stringable|null $filter = null,
        public bool $encodeContent = false,
        public string|null $class = null,
        public string|null $headerClass = null,
        public string|null $bodyClass = null,
        public string|null $headerStyle = null,
        public string|null $filterClass = null,
        public string|null $filterStyle = null,
    ) {}

    /**
     * Returns the renderer GridView resolves this column through.
     *
     * @return class-string<GridColumnRenderer> Renderer class GridView instantiates for this column.
     */
    public function getRenderer(): string
    {
        return GridColumnRenderer::class;
    }

    /**
     * Returns whether the column renders.
     *
     * @return bool `true` when the column renders; `false` when it is hidden.
     */
    public function isVisible(): bool
    {
        return true;
    }
}
