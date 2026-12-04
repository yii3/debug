<?php

declare(strict_types=1);

/**
 * Debugger shell fixture rendering only the debugger base it receives.
 *
 * @var string $debugBaseUrl Base URL every debugger URL starts with.
 */
?>
<main data-yii-debug-base-url="<?= htmlspecialchars($debugBaseUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"></main>
