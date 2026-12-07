<?php

namespace App\Console\Commands;

use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\VocabularyImportException;
use App\Models\OmopVocabularyVersion;
use App\Models\User;
use App\Services\Vocabulary\AthenaFiles;
use App\Services\Vocabulary\VocabularyActivator;
use App\Services\Vocabulary\VocabularyDatabases;
use App\Services\Vocabulary\VocabularyImportCoordinator;
use App\Services\Vocabulary\VocabularyImportPlanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class ImportOmopVocabs extends Command
{
    protected $signature = 'app:import-omop-vocabs
        {path : Folder holding the unpacked Athena vocabulary files}
        {--label= : Name to identify this version by}
        {--chunk-size-mb= : Size of each loading chunk in MB}
        {--user= : ID of the admin starting the import}';

    protected $description = 'Import an Athena OMOP vocabulary release into a new vocabulary version. The live vocabulary is never changed; activate the version afterwards.';

    public function handle(
        AthenaFiles $athenaFiles,
        VocabularyDatabases $databases,
        VocabularyActivator $activator,
        VocabularyImportPlanner $planner,
        VocabularyImportCoordinator $coordinator
    ): int {
        $path = rtrim((string) $this->argument('path'), '/');
        if (! is_dir($path)) {
            $this->error("Folder not found: {$path}");

            return self::FAILURE;
        }

        $userId = $this->option('user') === null ? null : (int) $this->option('user');
        if ($userId !== null && ! User::whereKey($userId)->exists()) {
            $this->error("User {$userId} doesn't exist.");

            return self::FAILURE;
        }

        $files = collect(File::files($path))
            ->map(fn ($file) => ['name' => $file->getFilename(), 'size_bytes' => $file->getSize()])
            ->sortBy('name')
            ->values()
            ->all();

        $described = $athenaFiles->describe($files);
        if (! $this->headersAreValid($athenaFiles, $path, $described)) {
            return self::FAILURE;
        }

        $baseline = $databases->exclusively(fn () => $activator->ensureBaseline());
        if ($baseline !== null) {
            $this->line("Live vocabulary is version {$baseline->id} ({$baseline->label}, release ".($baseline->athena_release ?? 'unknown').').');
        }

        try {
            $version = $planner->create(
                (string) ($this->option('label') ?? 'CLI import '.now()->format('Y-m-d H:i')),
                $this->option('chunk-size-mb') === null ? null : (int) $this->option('chunk-size-mb'),
                $files,
                OmopVocabularyVersionSource::CLI,
                $athenaFiles->diskName(),
                $athenaFiles->newPrefix(),
                $userId
            );
        } catch (VocabularyImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Created vocabulary version {$version->id} ({$version->label}).");
        $this->line("   Follow it from another session with: php artisan app:omop-vocabulary-list {$version->id} --watch");
        foreach ($described as $file) {
            if ($file['table'] === null) {
                $this->line("   - skipped {$file['name']} ({$file['reason']})");
            }
        }

        try {
            foreach ($version->recognisedFiles() as $file) {
                $this->line("   - copying {$file['name']} (".number_format($file['size_bytes']).' bytes) to storage');
                $athenaFiles->putFile($version->source_prefix.'/'.$file['name'], $path.'/'.$file['name']);
            }

            $coordinator->queue($version);
        } catch (Throwable $e) {
            $coordinator->fail($version->id, $e->getMessage());
        }

        return $this->report($version->refresh());
    }

    private function headersAreValid(AthenaFiles $athenaFiles, string $path, array $described): bool
    {
        $valid = true;

        foreach ($described as $file) {
            if ($file['table'] === null) {
                continue;
            }

            $handle = fopen($path.'/'.$file['name'], 'r');
            $header = (string) fgets($handle);
            fclose($handle);

            $problem = $athenaFiles->headerProblem($file['name'], $file['table'], $header);
            if ($problem !== null) {
                $this->error($problem);
                $valid = false;
            }
        }

        return $valid;
    }

    private function report(OmopVocabularyVersion $version): int
    {
        if ($version->status === OmopVocabularyVersionStatus::READY) {
            $this->info("Version {$version->id} is ready.");
            $this->line("   Check it with: php artisan app:omop-vocabulary-list {$version->id}");
            $this->line("   Then make it live with: php artisan app:omop-vocabulary-activate {$version->id}");

            return self::SUCCESS;
        }

        $this->error("Version {$version->id} is {$version->status->value}: {$version->error}");
        $this->line("   Resume it with: php artisan app:omop-vocabulary-resume {$version->id}");

        return self::FAILURE;
    }
}
