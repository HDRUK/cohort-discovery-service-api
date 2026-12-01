<?php

namespace App\Console\Commands;

use App\Enums\OmopVocabularyImportMode;
use App\Enums\OmopVocabularyVersionSource;
use App\Enums\OmopVocabularyVersionStatus;
use App\Exceptions\VocabularyImportException;
use App\Models\OmopVocabularyVersion;
use App\Models\User;
use App\Services\OmopVocabulary\VocabularyFileCatalogue;
use App\Services\OmopVocabulary\VocabularyFileStore;
use App\Services\OmopVocabulary\VocabularyImportCoordinator;
use App\Services\OmopVocabulary\VocabularyImportStarter;
use App\Services\OmopVocabulary\VocabularyVersionPresenter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class ImportOmopVocabs extends Command
{
    private const FOLLOW_INTERVAL_SECONDS = 5;

    private const TERMINAL_STATUSES = [
        OmopVocabularyVersionStatus::READY,
        OmopVocabularyVersionStatus::FAILED,
        OmopVocabularyVersionStatus::CANCELLED,
    ];

    protected $signature = 'app:import-omop-vocabs
        {path : Folder holding the unpacked Athena vocabulary files}
        {--mode=fresh : fresh (a full release) or append (extra vocabularies merged onto a base version)}
        {--base= : Version to append onto. Defaults to the newest ready or active version}
        {--label= : Name shown in the admin portal}
        {--chunk-size-mb= : Size of each loading job in MB}
        {--user= : ID of the admin starting the import}
        {--sync : Run the whole import in this process instead of on Horizon (local dev)}
        {--follow : Print progress until the import finishes}';

    protected $description = 'Import an Athena OMOP vocabulary release into a new vocabulary version. The live vocabulary is never changed; activate the version afterwards.';

    public function handle(
        VocabularyFileCatalogue $catalogue,
        VocabularyFileStore $store,
        VocabularyImportStarter $starter,
        VocabularyImportCoordinator $coordinator,
        VocabularyVersionPresenter $presenter
    ): int {
        $path = rtrim((string) $this->argument('path'), '/');
        if (! is_dir($path)) {
            $this->error("Folder not found: {$path}");

            return self::FAILURE;
        }

        $mode = OmopVocabularyImportMode::tryFrom((string) $this->option('mode'));
        if ($mode === null) {
            $this->error('--mode must be fresh or append.');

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

        $described = $catalogue->describe($files);
        if (! $this->headersAreValid($catalogue, $path, $described)) {
            return self::FAILURE;
        }

        if ($this->option('sync')) {
            config(['omop.imports.queue_connection' => 'sync']);
        }

        try {
            $version = $starter->create(
                (string) ($this->option('label') ?? 'CLI import '.now()->format('Y-m-d H:i')),
                $mode,
                $this->option('base') === null ? null : (int) $this->option('base'),
                $this->option('chunk-size-mb') === null ? null : (int) $this->option('chunk-size-mb'),
                $files,
                OmopVocabularyVersionSource::CLI,
                $store->diskName(),
                $store->newPrefix(),
                $userId
            );
        } catch (VocabularyImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Created vocabulary version {$version->id} ({$version->label}).");
        foreach ($described as $file) {
            if ($file['table'] === null) {
                $this->line("   - skipped {$file['name']} ({$file['reason']})");
            }
        }

        foreach ($version->recognisedFiles() as $file) {
            $this->line("   - uploading {$file['name']} (".number_format($file['size_bytes']).' bytes)');
            $store->putFile($version->source_prefix.'/'.$file['name'], $path.'/'.$file['name']);
        }

        try {
            $coordinator->queue($version);
        } catch (Throwable $e) {
            $this->error('The import failed: '.$e->getMessage());
        }

        if ($this->option('follow') && ! $this->option('sync')) {
            $this->follow($version, $presenter);
        }

        return $this->report($version->refresh());
    }

    private function headersAreValid(VocabularyFileCatalogue $catalogue, string $path, array $described): bool
    {
        $valid = true;

        foreach ($described as $file) {
            if ($file['table'] === null) {
                continue;
            }

            $handle = fopen($path.'/'.$file['name'], 'r');
            $header = (string) fgets($handle);
            fclose($handle);

            $problem = $catalogue->headerProblem($file['name'], $file['table'], $header);
            if ($problem !== null) {
                $this->error($problem);
                $valid = false;
            }
        }

        return $valid;
    }

    private function follow(OmopVocabularyVersion $version, VocabularyVersionPresenter $presenter): void
    {
        while (! in_array($version->refresh()->status, self::TERMINAL_STATUSES, true)) {
            $progress = $presenter->progress($version);
            $this->line(sprintf(
                '   %s / %s: %s%%',
                $progress['status'],
                $progress['phase'] ?? '-',
                $progress['percent'] ?? '-'
            ));

            sleep(self::FOLLOW_INTERVAL_SECONDS);
        }
    }

    private function report(OmopVocabularyVersion $version): int
    {
        if ($version->status === OmopVocabularyVersionStatus::FAILED) {
            $this->error("Version {$version->id} failed: {$version->error}");

            return self::FAILURE;
        }

        $this->info("Version {$version->id} is {$version->status->value}.");
        if ($version->status === OmopVocabularyVersionStatus::READY) {
            $this->line("   Review it in the admin portal, then run: php artisan app:omop-vocabulary-activate {$version->id}");
        }

        return self::SUCCESS;
    }
}
