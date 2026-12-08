<?php

declare(strict_types=1);

/**
 * Back-compat: old for-agents URL → agent demo page.
 */
header('Location: /demo.php', true, 301);
exit;
