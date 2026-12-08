<?php

namespace App\EnglishGalaxy;

use RuntimeException;

final class DictionaryRequestFailed extends RuntimeException
{
    public function __construct(int $page, public readonly int $status)
    {
        parent::__construct("English Galaxy, страница {$page}: HTTP {$status}.");
    }
}
