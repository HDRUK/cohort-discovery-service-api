<?php

namespace App\Rules;

use App\Enums\MissingDataTable;
use App\Models\Collection;
use App\Support\BunnyVersion;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses turning a table flag on (from off) when the collection's latest reported
 * BUNNY version cannot query that table. Collections with no known version are allowed.
 */
class SupportedByBunnyVersion implements DataAwareRule, ValidationRule
{
    private array $data = [];

    public function __construct(private MissingDataTable $table)
    {
    }

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! filter_var($value, FILTER_VALIDATE_BOOLEAN) || ! isset($this->data['id'])) {
            return;
        }

        $collection = Collection::with('latestMetadata')->find($this->data['id']);

        // The edit form sends every flag on each save, even ones the user didn't change, so
        // `true` here can just mean "already on". Only refuse flags that are off in the database,
        // or a simple rename would be refused. The observer turns such flags off later.
        if ($collection === null || $collection->{$this->table->flag()}) {
            return;
        }

        $bclink = $collection->latestMetadata?->bclink;

        if (BunnyVersion::supports($bclink, $this->table) === false) {
            $fail(sprintf(
                "This collection's BUNNY (%s) can't query %s data. It needs BUNNY %s or newer.",
                $bclink,
                strtolower($this->table->value),
                $this->table->minimumBunnyVersion(),
            ));
        }
    }
}
