<?php

namespace App\Console\Commands;

use App\Models\OmopVocabularyVersion;
use Illuminate\Console\Command;

class ListOmopVocabularyVersions extends Command
{
    protected $signature = 'app:omop-vocabulary-list';

    protected $description = 'List OMOP vocabulary versions, their status and the Athena release each one holds.';

    public function handle(): int
    {
        $versions = OmopVocabularyVersion::orderByDesc('id')->get();

        if ($versions->isEmpty()) {
            $this->info('No vocabulary versions are registered yet.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Label', 'Status', 'Source', 'Release', 'CDM', 'Database', 'Activated'],
            $versions->map(fn (OmopVocabularyVersion $version) => [
                $version->id,
                $version->label,
                $version->status->value,
                $version->source->value,
                $version->athena_release ?? '—',
                $version->cdm_version,
                $version->database_name ?? '—',
                $version->activated_at?->toDateTimeString() ?? '—',
            ])
        );

        return self::SUCCESS;
    }
}
