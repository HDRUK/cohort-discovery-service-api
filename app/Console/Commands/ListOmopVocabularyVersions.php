<?php

namespace App\Console\Commands;

use App\Enums\OmopVocabularyImportChunkStatus;
use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use App\Services\Vocabulary\VocabularySchema;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class ListOmopVocabularyVersions extends Command
{
    private const IN_PROGRESS_STATUSES = [
        OmopVocabularyVersionStatus::UPLOADING,
        OmopVocabularyVersionStatus::QUEUED,
        OmopVocabularyVersionStatus::IMPORTING,
        OmopVocabularyVersionStatus::ACTIVATING,
    ];

    private const SCHEMA_CHECKED_STATUSES = [
        OmopVocabularyVersionStatus::READY,
        OmopVocabularyVersionStatus::ACTIVE,
    ];

    private const CLEAR_SCREEN = "\033[H\033[2J";

    protected $signature = 'app:omop-vocabulary-list
        {version? : Show one version in detail instead of listing them all}
        {--watch : Keep refreshing the version until its import or activation finishes}
        {--interval=5 : Seconds between refreshes when watching}';

    protected $description = 'List OMOP vocabulary versions, or show one version\'s import progress, warnings and schema check.';

    public function handle(VocabularySchema $schema): int
    {
        if ($this->argument('version') === null) {
            if ($this->option('watch')) {
                $this->error('--watch needs a version ID.');

                return self::FAILURE;
            }

            return $this->listAll();
        }

        $version = OmopVocabularyVersion::find($this->argument('version'));
        if ($version === null) {
            $this->error("Vocabulary version [{$this->argument('version')}] not found.");

            return self::FAILURE;
        }

        if (! $this->option('watch')) {
            $this->renderDetail($version);
            $this->renderSchemaCheck($version, $schema);

            return self::SUCCESS;
        }

        $interval = max(1, (int) $this->option('interval'));
        while (true) {
            $version->refresh();
            $this->output->write(self::CLEAR_SCREEN);
            $this->renderDetail($version);

            if (! in_array($version->status, self::IN_PROGRESS_STATUSES, true)) {
                return $version->status === OmopVocabularyVersionStatus::FAILED ? self::FAILURE : self::SUCCESS;
            }

            sleep($interval);
        }
    }

    private function listAll(): int
    {
        $versions = OmopVocabularyVersion::orderByDesc('id')->get();

        if ($versions->isEmpty()) {
            $this->info('No vocabulary versions are registered yet. The live vocabulary is registered as the baseline when the first import starts.');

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

    private function renderDetail(OmopVocabularyVersion $version): void
    {
        $this->info(sprintf(
            'Version %d (%s) | %s | phase %s | release %s | %s old',
            $version->id,
            $version->label,
            $version->status->value,
            $version->phase->value ?? '-',
            $version->athena_release ?? '-',
            $version->created_at->diffForHumans(now(), CarbonInterface::DIFF_ABSOLUTE)
        ));
        $this->line('Database: '.($version->database_name ?? '-'));

        $chunks = $version->chunks()->orderBy('id')->get();
        $this->renderFiles($chunks->where('phase', OmopVocabularyImportPhase::LOAD));
        $this->renderIndexes($chunks->where('phase', OmopVocabularyImportPhase::INDEX));
        $this->renderRowCounts($version);
        $this->renderWarnings($version, $chunks);

        if ($version->error !== null) {
            $this->error("Error: {$version->error}");
        }
    }

    private function renderFiles(Collection $loadChunks): void
    {
        if ($loadChunks->isEmpty()) {
            return;
        }

        $this->table(
            ['File', 'Chunks done', 'Rows', 'Malformed', 'Failed'],
            $loadChunks->groupBy('file')->map(fn (Collection $chunks, string $file) => [
                $file,
                $chunks->where('status', OmopVocabularyImportChunkStatus::DONE)->count().'/'.$chunks->count(),
                number_format($chunks->sum('rows_loaded')),
                number_format($chunks->sum('malformed_rows')),
                $chunks->where('status', OmopVocabularyImportChunkStatus::FAILED)->count(),
            ])->values()->all()
        );
    }

    private function renderIndexes(Collection $indexChunks): void
    {
        if ($indexChunks->isEmpty()) {
            return;
        }

        $this->table(
            ['Index table', 'Status', 'Took'],
            $indexChunks->map(fn (OmopVocabularyImportChunk $chunk) => [
                $chunk->table_name,
                $chunk->status->value,
                $chunk->started_at === null
                    ? '-'
                    : $chunk->started_at->diffForHumans($chunk->finished_at ?? now(), CarbonInterface::DIFF_ABSOLUTE),
            ])->values()->all()
        );
    }

    private function renderRowCounts(OmopVocabularyVersion $version): void
    {
        if (empty($version->row_counts)) {
            return;
        }

        $this->table(
            ['Table', 'Rows'],
            collect($version->row_counts)->map(fn (int $rows, string $table) => [$table, number_format($rows)])->values()->all()
        );
    }

    private function renderWarnings(OmopVocabularyVersion $version, Collection $chunks): void
    {
        foreach ($version->warnings ?? [] as $warning) {
            $this->warn("Warning ({$warning['code']}): ".($warning['message'] ?? implode('; ', $warning['details'] ?? [])));
        }

        $samples = $chunks->pluck('malformed_samples')->filter()->flatten()->take(5);
        foreach ($samples as $sample) {
            $this->line("   malformed: {$sample}");
        }
    }

    private function renderSchemaCheck(OmopVocabularyVersion $version, VocabularySchema $schema): void
    {
        if (! in_array($version->status, self::SCHEMA_CHECKED_STATUSES, true) || $version->database_name === null) {
            return;
        }

        $differences = $schema->differences($version->database_name);
        if ($differences === []) {
            $this->info('Schema: matches database/migrations_omop.');

            return;
        }

        $this->error('Schema differs from database/migrations_omop:');
        foreach ($differences as $difference) {
            $this->line("  - {$difference}");
        }
    }
}
