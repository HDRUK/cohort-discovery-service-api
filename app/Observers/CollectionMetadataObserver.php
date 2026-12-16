<?php

namespace App\Observers;

use App\Enums\MissingDataTable;
use App\Models\CollectionMetadata;
use App\Support\BunnyVersion;
use Illuminate\Support\Facades\Log;

class CollectionMetadataObserver
{
    /**
     * Turns off any table flag that the newly reported BUNNY version can't query.
     * It never turns a flag on: whether BUNNY has a table enabled isn't reported.
     */
    public function created(CollectionMetadata $metadata): void
    {
        $collection = $metadata->collection;
        if ($collection === null) {
            return;
        }

        foreach (MissingDataTable::cases() as $table) {
            $flag = $table->flag();

            if ($collection->{$flag} && BunnyVersion::supports($metadata->bclink, $table) === false) {
                $collection->{$flag} = false;

                Log::warning(sprintf(
                    'Turned off %s for collection %d: BUNNY %s is older than %s.',
                    $flag,
                    $collection->id,
                    $metadata->bclink,
                    $table->minimumBunnyVersion(),
                ));
            }
        }

        if ($collection->isDirty()) {
            $collection->save();
        }
    }
}
