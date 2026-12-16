<?php

namespace App\Rules;

use App\Enums\MissingDataTable;
use App\Models\Collection;
use App\Support\BunnyVersion;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses turning a table flag on when the collection's latest reported BUNNY
 * version cannot query that table. Collections with no known version are allowed.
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

        $bclink = Collection::with('latestMetadata')->find($this->data['id'])?->latestMetadata?->bclink;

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
