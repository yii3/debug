<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Action;

use HttpSoft\Message\{ResponseFactory, StreamFactory};
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Yii3\Debug\Action\DownloadMailAction;
use Yii3\Debug\Mail\MailFileStore;
use Yii3\Debug\Tests\Support\{HelperFactory, TemporaryDirectory};

use function file_put_contents;
use function mkdir;
use function symlink;

/**
 * Unit tests for {@see DownloadMailAction} streaming stored `.eml` files and rejecting unknown or unsafe names.
 */
final class DownloadMailActionTest extends TestCase
{
    /**
     * Name in the format the mail store generates.
     */
    private const string STORED = '20261212-150022-0000000a.eml';

    private string $root = '';

    public function testDownloadStreamsTheStoredMessageAsAnAttachment(): void
    {
        $response = $this->action()(HelperFactory::createRequest(uri: '/debug/download-mail?file=' . self::STORED));

        self::assertSame(
            200,
            $response->getStatusCode(),
            'Stored file must be served.',
        );
        self::assertSame(
            'message/rfc822',
            $response->getHeaderLine('Content-Type'),
            'Body must be typed as a message.',
        );
        self::assertSame(
            'attachment; filename="' . self::STORED . '"',
            $response->getHeaderLine('Content-Disposition'),
            'File must download under its stored name.',
        );
        self::assertSame(
            "Subject: stored\r\n\r\nBody",
            (string) $response->getBody(),
            'File must be streamed as is.',
        );
    }

    public function testMissingUnsafeOrUnknownNamesAnswerNotFound(): void
    {
        $action = $this->action();

        $queries = [
            '',
            '?file=',
            '?file[]=' . self::STORED,
            '?file=20261212-150022-0000000b.eml',
            '?file=../outside.eml',
            '?file=..',
            '?file=notes.eml',
            '?file=1797087622-02303db18be0a962.lease',
        ];

        foreach ($queries as $query) {
            $response = $action(HelperFactory::createRequest(uri: "/debug/download-mail{$query}"));

            self::assertSame(404, $response->getStatusCode(), "Query '{$query}' must not be served.");
            self::assertSame(
                'text/plain; charset=UTF-8',
                $response->getHeaderLine('Content-Type'),
                "Query '{$query}' must answer in plain text.",
            );
            self::assertSame(
                'Mail file not found',
                (string) $response->getBody(),
                'Body must match the Yii2 text.',
            );
        }
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testSymbolicLinkWithAGeneratedNameAnswersNotFound(): void
    {
        $link = '20261212-150022-0000000c.eml';

        symlink("{$this->root}/outside.eml", "{$this->root}/mail/{$link}");

        $response = $this->action()(HelperFactory::createRequest(uri: "/debug/download-mail?file={$link}"));

        self::assertSame(
            404,
            $response->getStatusCode(),
            'A link must not be served.',
        );
        self::assertSame(
            'Mail file not found',
            (string) $response->getBody(),
            'The link target must not be streamed.',
        );
    }

    protected function setUp(): void
    {
        $this->root = TemporaryDirectory::create('yii3-debug-mail-download-');

        mkdir("{$this->root}/mail");
        file_put_contents("{$this->root}/mail/" . self::STORED, "Subject: stored\r\n\r\nBody");
        file_put_contents("{$this->root}/mail/notes.eml", 'notes');
        file_put_contents("{$this->root}/mail/1797087622-02303db18be0a962.lease", '');
        file_put_contents("{$this->root}/outside.eml", 'outside');
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    private function action(): DownloadMailAction
    {
        return new DownloadMailAction(
            new MailFileStore("{$this->root}/mail"),
            new ResponseFactory(),
            new StreamFactory(),
        );
    }
}
