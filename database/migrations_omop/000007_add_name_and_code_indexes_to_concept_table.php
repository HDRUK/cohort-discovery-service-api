<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('concept', function (Blueprint $table) {
            if (! Schema::hasIndex('concept', 'idx_concept_name')) {
                $table->index('concept_name', 'idx_concept_name');
            }

            if (! Schema::hasIndex('concept', 'idx_concept_code')) {
                $table->index('concept_code', 'idx_concept_code');
            }
        });
    }

    public function down(): void
    {
        Schema::table('concept', function (Blueprint $table) {
            $table->dropIndex('idx_concept_name');
            $table->dropIndex('idx_concept_code');
        });
    }
};
