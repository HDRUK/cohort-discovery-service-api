<?php

namespace App\Jobs;

use App\Models\Distribution;
use App\Models\LocalConceptAncestor;
use App\Models\Omop\ConceptAncestor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class PopulateLocalConceptAncestors implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const LOCK_KEY = 'populate-local-concept-ancestors';

    private const LOCK_SECONDS = 3600;

    public int $lockWaitSeconds = 600;

    public function handle(): void
    {
        Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS)->block($this->lockWaitSeconds, fn () => $this->rebuild());
    }

    private function rebuild(): void
    {
        $table = (new LocalConceptAncestor())->getTable();
        $staging = "{$table}_new";
        $retired = "{$table}_old";

        DB::statement("DROP TABLE IF EXISTS `{$staging}`");
        DB::statement("CREATE TABLE `{$staging}` LIKE `{$table}`");

        try {
            $this->fill($staging);

            DB::statement("DROP TABLE IF EXISTS `{$retired}`");
            DB::statement("RENAME TABLE `{$table}` TO `{$retired}`, `{$staging}` TO `{$table}`");
            DB::statement("DROP TABLE IF EXISTS `{$retired}`");
        } catch (Throwable $e) {
            DB::statement("DROP TABLE IF EXISTS `{$staging}`");

            throw $e;
        }
    }

    private function fill(string $table): void
    {
        $conceptIds = Distribution::whereNotNull('concept_id')
            ->where('concept_id', '>', 0)
            ->distinct()
            ->pluck('concept_id')
            ->values();

        if ($conceptIds->isEmpty()) {
            return;
        }

        ConceptAncestor::query()
            ->selectRaw('ancestor_concept_id as parent_concept_id, descendant_concept_id as child_concept_id')
            ->whereIn('ancestor_concept_id', $conceptIds)
            ->whereIn('descendant_concept_id', $conceptIds)
            ->whereColumn('ancestor_concept_id', '!=', 'descendant_concept_id')
            ->where('min_levels_of_separation', 1)
            ->orderBy('ancestor_concept_id')
            ->orderBy('descendant_concept_id')
            ->toBase()
            ->chunk(500, function ($rows) use ($table) {
                $payload = [];
                foreach ($rows as $r) {
                    $payload[] = [
                        'parent_concept_id' => (int) $r->parent_concept_id,
                        'child_concept_id' => (int) $r->child_concept_id,
                    ];
                }
                $payload = collect($payload)
                    ->unique(fn ($r) => $r['parent_concept_id'].'-'.$r['child_concept_id'])
                    ->values()
                    ->all();

                if (! empty($payload)) {
                    DB::table($table)->insertOrIgnore($payload);
                }
            });
    }
}
