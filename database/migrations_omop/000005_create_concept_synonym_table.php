<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('concept_synonym')) {
            return;
        }

        Schema::create('concept_synonym', function (Blueprint $table) {
            $table->unsignedBigInteger('concept_id');
            $table->string('concept_synonym_name', 1000);
            $table->unsignedBigInteger('language_concept_id');

            $table->index('concept_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('concept_synonym');
    }
};
