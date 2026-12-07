<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('vocabulary')) {
            Schema::create('vocabulary', function (Blueprint $table) {
                $table->string('vocabulary_id')->primary();
                $table->string('vocabulary_name');
                $table->string('vocabulary_reference')->nullable();
                $table->string('vocabulary_version')->nullable();
                $table->unsignedBigInteger('vocabulary_concept_id');
            });
        }

        if (! Schema::hasTable('domain')) {
            Schema::create('domain', function (Blueprint $table) {
                $table->string('domain_id')->primary();
                $table->string('domain_name');
                $table->unsignedBigInteger('domain_concept_id');
            });
        }

        if (! Schema::hasTable('concept_class')) {
            Schema::create('concept_class', function (Blueprint $table) {
                $table->string('concept_class_id')->primary();
                $table->string('concept_class_name');
                $table->unsignedBigInteger('concept_class_concept_id');
            });
        }

        if (! Schema::hasTable('relationship')) {
            Schema::create('relationship', function (Blueprint $table) {
                $table->string('relationship_id')->primary();
                $table->string('relationship_name');
                $table->string('is_hierarchical', 1);
                $table->string('defines_ancestry', 1);
                $table->string('reverse_relationship_id');
                $table->unsignedBigInteger('relationship_concept_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('relationship');
        Schema::dropIfExists('concept_class');
        Schema::dropIfExists('domain');
        Schema::dropIfExists('vocabulary');
    }
};
