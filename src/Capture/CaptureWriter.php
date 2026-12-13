<?php

declare(strict_types=1);

namespace Yii3\Debug\Capture;

use PHPForge\Debug\Collector\CollectorCoordinator;
use PHPForge\Debug\Panel\Db\{DbSnapshot, DbSummary};
use PHPForge\Debug\Storage\{DebugSnapshot, RequestSummary, SnapshotStore};
use Throwable;
use Yii3\Debug\Collector\MailCollector;
use Yii3\Debug\Middleware\ToolbarOptions;

/**
 * Writes one capture to the snapshot store, for HTTP requests and console commands alike.
 *
 * The summary counts the messages the Mail collector captured, so the History grid agrees with the Mail panel even when
 * a message file could not be stored, and it records the `.eml` files actually stored, so a capture rotated out of the
 * history, or one that failed to commit, takes its files along, as the Yii2 log target does.
 */
final readonly class CaptureWriter
{
    /**
     * Creates a writer for the given store, retention settings, and collectors.
     *
     * @param SnapshotStore $store Store the capture is written to.
     * @param ToolbarOptions $options Settings carrying the history size and the excessive-caller threshold.
     * @param CollectorCoordinator|null $collectorCoordinator Coordinator owning the collectors, or `null` to write the
     * summary alone.
     */
    public function __construct(
        private SnapshotStore $store,
        private ToolbarOptions $options,
        private CollectorCoordinator|null $collectorCoordinator = null,
    ) {}

    /**
     * Captures every collector into the summary and writes the snapshot to the store.
     *
     * The database query count and the excessive callers are read from the captured Database panel. The mail files of
     * the capture are removed again when anything fails before the snapshot is committed, the assembly of the snapshot
     * included, and the files of the captures the store rotated out are deleted with them.
     *
     * @param RequestSummary $summary Metadata the capture is written for.
     *
     * @throws Throwable when the snapshot cannot be assembled or written.
     */
    public function write(RequestSummary $summary): void
    {
        $mailCollector = $this->collectorCoordinator?->collector('mail');
        $mailFiles = [];

        if ($mailCollector instanceof MailCollector) {
            $mailFiles = $mailCollector->mailFiles();
            $summary = $summary->withMail($mailCollector->messageCount(), $mailFiles);
        }

        try {
            $snapshot = $this->collectorCoordinator?->capture($summary) ?? new DebugSnapshot($summary, [], []);

            if (isset($snapshot->panels['db'])) {
                $database = new DbSummary(DbSnapshot::fromArray($snapshot->panels['db'], '$.panels.db')->entries());
                $snapshot = new DebugSnapshot(
                    $snapshot->summary->withDatabase(
                        $database->count,
                        $database->excessiveCallerCount($this->options->excessiveCallerThreshold),
                    ),
                    $snapshot->panels,
                    $snapshot->failures,
                );
            }

            if ($mailCollector instanceof MailCollector) {
                $reconcile = $mailCollector->prepareFileReconciliation();
            }

            $result = $this->store->writeSnapshotResult($snapshot, $this->options->historySize);
        } catch (Throwable $failure) {
            if ($mailCollector instanceof MailCollector) {
                $mailCollector->removeFiles($mailFiles);
            }

            throw $failure;
        }

        if ($mailCollector instanceof MailCollector) {
            $referencedFiles = [];

            foreach ($result->removed as $removed) {
                $mailCollector->removeFiles($removed->mailFiles);
            }

            foreach ($result->entries as $entry) {
                foreach ($entry->mailFiles as $file) {
                    $referencedFiles[] = $file;
                }
            }

            $reconcile($referencedFiles);
        }
    }
}
