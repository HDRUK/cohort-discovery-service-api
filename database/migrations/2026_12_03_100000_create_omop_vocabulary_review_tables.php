<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('omop_vocabulary_versions', function (Blueprint $table) {
            $table->foreignId('compared_to_version_id')->nullable()->after('rerun_of_version_id')
                ->constrained('omop_vocabulary_versions')->nullOnDelete();
            $table->json('delta_summary')->nullable()->after('vocabularies');
            $table->json('impact_summary')->nullable()->after('delta_summary');
        });

        Schema::create('omop_vocabulary_concept_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('omop_vocabulary_versions')->cascadeOnDelete();
            $table->unsignedBigInteger('concept_id');
            $table->string('concept_name')->nullable();
            $table->string('vocabulary_id')->nullable();
            $table->string('domain_id')->nullable();
            $table->string('change_type', 32);
            $table->json('changes')->nullable();
            $table->unsignedBigInteger('replacement_concept_id')->nullable();
            $table->string('replacement_relationship_id')->nullable();

            $table->index(['version_id', 'change_type']);
            $table->index(['version_id', 'concept_id']);
            $table->index(['version_id', 'vocabulary_id']);
        });

        Schema::create('omop_vocabulary_concept_impacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('omop_vocabulary_versions')->cascadeOnDelete();
            $table->unsignedBigInteger('concept_id');
            $table->string('concept_name')->nullable();
            $table->string('impact_type', 32);
            $table->string('severity', 16);
            $table->json('detail')->nullable();
            $table->json('collection_ids')->nullable();
            $table->unsignedInteger('ncollections')->default(0);
            $table->unsignedInteger('in_concept_sets')->default(0);

            $table->index(['version_id', 'severity']);
            $table->index(['version_id', 'impact_type']);
        });

        Schema::create('distribution_unknown_concepts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('collection_id');
            $table->unsignedBigInteger('concept_id');
            $table->text('reported_description')->nullable();
            $table->string('category')->nullable();
            $table->unsignedBigInteger('count')->default(0);

            $table->index('collection_id');
            $table->index('concept_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distribution_unknown_concepts');
        Schema::dropIfExists('omop_vocabulary_concept_impacts');
        Schema::dropIfExists('omop_vocabulary_concept_changes');

        Schema::table('omop_vocabulary_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('compared_to_version_id');
            $table->dropColumn(['delta_summary', 'impact_summary']);
        });
    }
};
