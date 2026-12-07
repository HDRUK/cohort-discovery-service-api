<?php

namespace App\Console\Commands;

use App\Enums\OmopVocabulary\VersionSource;
use App\Exceptions\VocabularyImportException;
use App\Models\OmopVocabularyVersion;
use App\Models\User;
use App\Services\Vocabulary\AthenaFiles;
use App\Services\Vocabulary\VersionActivator;
use App\Services\Vocabulary\VersionDatabases;
use App\Services\Vocabulary\ImportCoordinator;
use App\Services\Vocabulary\ImportPlanner;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ImportOmopVocabs extends Command
{
    protected $signature = 'app:import-omop-vocabs
        {path : Folder holding the unpacked Athena vocabulary files (a folder on --disk when given)}
        {--disk= : Read the files from this storage disk, e.g. gcs, instead of the local filesystem}
        {--label= : Name to identify this version by}
        {--chunk-size-mb= : Size of each loading chunk in MB}
        {--user= : ID of the admin starting the import}';

    private const HEADER_BYTES = 65536;

    private const LOCKED_MESSAGE = 'Another vocabulary import or activation is running (lock omop-vocabulary). Try again when it has finished.';

    protected $description = 'Import an Athena OMOP vocabulary release into a new vocabulary version. The live vocabulary is never changed; activate the version afterwards.';

    public function handle(
        AthenaFiles $athenaFiles,
        VersionDatabases $databases,
        VersionActivator $activator,
        ImportPlanner $planner,
        ImportCoordinator $coordinator
    ): int {
        $disk = $this->option('disk');
        $path = $disk === null ? rtrim((string) $this->argument('path'), '/') : trim((string) $this->argument('path'), '/');

        if ($disk !== null && config("filesystems.disks.{$disk}") === null) {
            $this->error("Storage disk [{$disk}] isn't configured.");

            return self::FAILURE;
        }

        if ($disk === null && ! is_dir($path)) {
            $this->error("Folder not found: {$path}");

            return self::FAILURE;
        }

        $userId = $this->option('user') === null ? null : (int) $this->option('user');
        if ($userId !== null && ! User::whereKey($userId)->exists()) {
            $this->error("User {$userId} doesn't exist.");

            return self::FAILURE;
        }

        $chunkSizeMb = $this->option('chunk-size-mb') === null ? null : (int) $this->option('chunk-size-mb');
        if ($chunkSizeMb !== null && $chunkSizeMb < 1) {
            $this->error('--chunk-size-mb must be at least 1.');

            return self::FAILURE;
        }

        $files = $disk === null ? $this->localFiles($path) : $this->diskFiles($disk, $path);
        if ($files === []) {
            $this->error("No files found in {$path}.");

            return self::FAILURE;
        }

        $described = $athenaFiles->describe($files);
        if (! $this->headersAreValid($athenaFiles, $disk, $path, $described)) {
            return self::FAILURE;
        }

        try {
            $baseline = $databases->exclusively(fn () => $activator->ensureBaseline());
        } catch (LockTimeoutException) {
            $this->error(self::LOCKED_MESSAGE);

            return self::FAILURE;
        }
        if ($baseline !== null) {
            $this->line("Live vocabulary is version {$baseline->id} ({$baseline->label}, release ".($baseline->athena_release ?? 'unknown').').');
        }

        try {
            $version = $planner->create(
                (string) ($this->option('label') ?? 'CLI import '.now()->format('Y-m-d H:i')),
                $chunkSizeMb,
                $files,
                VersionSource::CLI,
                $disk ?? $athenaFiles->diskName(),
                $disk === null ? $athenaFiles->newPrefix() : $path,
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
            if ($disk === null) {
                foreach ($version->recognisedFiles() as $file) {
                    $this->line("   - copying {$file['name']} (".number_format($file['size_bytes']).' bytes) to storage');
                    $athenaFiles->putFile($version->source_prefix.'/'.$file['name'], $path.'/'.$file['name']);
                }
            }

            $coordinator->queue($version);
        } catch (Throwable $e) {
            $coordinator->fail($version->id, $e->getMessage());
        }

        return $this->report($version->refresh());
    }

    private function localFiles(string $path): array
    {
        return collect(File::files($path))
            ->map(fn ($file) => ['name' => $file->getFilename(), 'size_bytes' => $file->getSize()])
            ->sortBy('name')
            ->values()
            ->all();
    }

    private function diskFiles(string $disk, string $path): array
    {
        $storage = Storage::disk($disk);

        return collect($storage->files($path))
            ->map(fn (string $file) => ['name' => basename($file), 'size_bytes' => $storage->size($file)])
            ->sortBy('name')
            ->values()
            ->all();
    }

    private function headersAreValid(AthenaFiles $athenaFiles, ?string $disk, string $path, array $described): bool
    {
        $valid = true;

        foreach ($described as $file) {
            if ($file['table'] === null) {
                continue;
            }

            $header = $disk === null
                ? $this->localHeader($path.'/'.$file['name'])
                : (string) strtok($athenaFiles->forDisk($disk)->read($path.'/'.$file['name'], 0, min(self::HEADER_BYTES, $file['size_bytes'])), "\n");

            $problem = $athenaFiles->headerProblem($file['name'], $file['table'], $header);
            if ($problem !== null) {
                $this->error($problem);
                $valid = false;
            }
        }

        return $valid;
    }

    private function localHeader(string $file): string
    {
        $handle = fopen($file, 'r');
        $header = (string) fgets($handle);
        fclose($handle);

        return $header;
    }

    private function report(OmopVocabularyVersion $version): int
    {
        if ($version->getState() === OmopVocabularyVersion::STATUS_READY) {
            $this->info("Version {$version->id} is ready.");
            $this->line("   Check it with: php artisan app:omop-vocabulary-list {$version->id}");
            $this->line("   Then make it live with: php artisan app:omop-vocabulary-activate {$version->id}");

            return self::SUCCESS;
        }

        if (in_array($version->getState(), [OmopVocabularyVersion::STATUS_QUEUED, ...OmopVocabularyVersion::IMPORT_STAGES], true)) {
            $this->info("Version {$version->id} is {$version->getState()} on the vocabulary queue.");
            $this->line("   Follow it with: php artisan app:omop-vocabulary-list {$version->id} --watch");

            return self::SUCCESS;
        }

        $this->error("Version {$version->id} is {$version->getState()}: {$version->error}");
        $this->line("   Resume it with: php artisan app:omop-vocabulary-resume {$version->id}");

        return self::FAILURE;
    }
}
