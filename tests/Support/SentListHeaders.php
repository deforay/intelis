<?php

/**
 * Stands in for PHP's header() inside App\Utilities. On the command line PHP keeps no
 * list of the headers a page sends. Load it before the page, in a separate process.
 */

declare(strict_types=1);

namespace App\Utilities;

function headers_sent(): bool
{
    return false;
}

function header(string $header): void
{
    $GLOBALS['sentListHeaders'][] = $header;
}
