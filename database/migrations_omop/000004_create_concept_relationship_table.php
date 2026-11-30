<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('concept_relationship')) {
            return;
        }

        Schema::create('concept_relationship', function (Blueprint $table) {
            $table->unsignedBigInteger('concept_id_1');
            $table->unsignedBigInteger('concept_id_2');
            $table->string('relationship_id');
            $table->date('valid_start_date');
            $table->date('valid_end_date');
            $table->string('invalid_reason', 1)->nullable();

            $table->primary(['concept_id_1', 'concept_id_2', 'relationship_id']);
            $table->index('concept_id_2');
            $table->index('relationship_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('concept_relationship');
    }
};
