<?php

namespace App\Support;

use App\Enums\MissingDataTable;

/**
 * Reads the BUNNY version that collections report in `collection_metadata.bclink`.
 */
final class BunnyVersion
{
    /**
     * Whether the BUNNY version can query the table, or null when the version
     * is missing or unreadable, in which case callers leave the flag alone.
     */
    public static function supports(?string $bclink, MissingDataTable $table): ?bool
    {
        // Dev builds report versions like 1.9.9.dev1+g31b6d5aee, so only the leading x.y.z is compared.
        if ($bclink === null || ! preg_match('/^\d+\.\d+\.\d+/', $bclink, $match)) {
            return null;
        }

        return version_compare($match[0], $table->minimumBunnyVersion(), '>=');
    }
}
