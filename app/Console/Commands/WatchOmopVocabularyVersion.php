<?php

namespace App\Console\Commands;

use App\Enums\OmopVocabularyImportPhase;
use App\Enums\OmopVocabularyVersionStatus;
use App\Models\OmopVocabularyConceptChange;
use App\Models\OmopVocabularyConceptImpact;
use App\Models\OmopVocabularyImportChunk;
use App\Models\OmopVocabularyVersion;
use App\Services\OmopVocabulary\VocabularyVersionPresenter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WatchOmopVocabularyVersion extends Command
{
    private const IN_PROGRESS_STATUSES = [
        OmopVocabularyVersionStatus::UPLOADING,
        OmopVocabularyVersionStatus::QUEUED,
        OmopVocabularyVersionStatus::IMPORTING,
        OmopVocabularyVersionStatus::ACTIVATING,
    ];

    private const CLEAR_SCREEN = "\033[H\033[2J";

    protected $signature = 'app:omop-vocabulary-watch
        {version? : Version to watch. Defaults to the newest version}
        {--interval=5 : Seconds between refreshes}';

    protected $description = 'Watch an OMOP vocabulary version import or activation until it finishes, file by file and table by table.';

    public function handle(VocabularyVersionPresenter $presenter): int
    {
        $version = $this->argument('version') === null
            ? OmopVocabularyVersion::orderByDesc('id')->first()
            : OmopVocabularyVersion::find($this->argument('version'));

        if ($version === null) {
            $this->error('Vocabulary version not found.');

            return self::FAILURE;
        }

        $interval = max(1, (int) $this->option('interval'));

        while (true) {
            $version->refresh();
            $this->output->write(self::CLEAR_SCREEN);
            $this->render($version, $presenter->progress($version));

            if (! in_array($version->status, self::IN_PROGRESS_STATUSES, true)) {
                return $version->status === OmopVocabularyVersionStatus::FAILED ? self::FAILURE : self::SUCCESS;
            }

            sleep($interval);
        }
    }

    private function render(OmopVocabularyVersion $version, array $progress): void
    {
        $this->info(sprintf(
            'Version %d (%s) | %s | %s | %s%% | %s elapsed',
            $version->id,
            $version->label,
            $progress['status'],
            $progress['phase'] ?? '-',
            $progress['percent'] ?? '-',
            $version->created_at->diffForHumans(now(), true)
        ));

        if ($progress['copy'] !== null) {
            $this->line("Copy from base: {$progress['copy']['chunks_done']}/{$progress['copy']['chunks_total']} chunks");
        }

        $this->table(
            ['File', 'Chunks', 'Rows', 'Malformed', 'Status'],
            array_map(fn (array $file) => [
                $file['name'],
                "{$file['chunks_done']}/{$file['chunks_total']}",
                number_format($file['rows_loaded']),
                number_format($file['malformed_rows']),
                $file['status'],
            ], $progress['files'])
        );

        $indexChunks = OmopVocabularyImportChunk::where('version_id', $version->id)
            ->where('phase', OmopVocabularyImportPhase::INDEX)
            ->orderBy('id')
            ->get();

        if ($indexChunks->isNotEmpty()) {
            $this->table(
                ['Index table', 'Status', 'Took'],
                $indexChunks->map(fn (OmopVocabularyImportChunk $chunk) => [
                    $chunk->table_name,
                    $chunk->status->value,
                    $chunk->started_at === null ? '-' : $chunk->started_at->diffForHumans($chunk->finished_at ?? now(), true),
                ])->all()
            );
        }

        $this->renderReview($version);

        if ($progress['error'] !== null) {
            $this->error("Error: {$progress['error']}");
        }
    }

    private function renderReview(OmopVocabularyVersion $version): void
    {
        $changes = OmopVocabularyConceptChange::where('version_id', $version->id)
            ->selectRaw('change_type, COUNT(*) AS total')
            ->groupBy('change_type')
            ->pluck('total', 'change_type');
        $impacts = OmopVocabularyConceptImpact::where('version_id', $version->id)->count();

        if ($changes->isNotEmpty() || $impacts > 0) {
            $this->table(
                ['Review', 'Rows written'],
                [
                    ...$changes->map(fn (int $total, string $type) => ["change: {$type}", number_format($total)])->values()->all(),
                    ['impacts', number_format($impacts)],
                ]
            );
        }

        if (! in_array($version->phase, [OmopVocabularyImportPhase::FINALISE, OmopVocabularyImportPhase::DELTA, OmopVocabularyImportPhase::IMPACT], true)) {
            return;
        }

        $running = DB::selectOne(
            'SELECT TIME AS seconds, STATE AS state, LEFT(INFO, 100) AS statement FROM information_schema.PROCESSLIST
             WHERE COMMAND <> ? AND ID <> CONNECTION_ID() AND INFO IS NOT NULL ORDER BY TIME DESC LIMIT 1',
            ['Sleep']
        );

        if ($running !== null) {
            $this->line("MySQL, {$running->seconds}s, {$running->state}: {$running->statement}");
        }
    }
}
