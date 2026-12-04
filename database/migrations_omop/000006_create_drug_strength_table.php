<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('drug_strength')) {
            return;
        }

        Schema::create('drug_strength', function (Blueprint $table) {
            $table->unsignedBigInteger('drug_concept_id');
            $table->unsignedBigInteger('ingredient_concept_id');
            $table->double('amount_value')->nullable();
            $table->unsignedBigInteger('amount_unit_concept_id')->nullable();
            $table->double('numerator_value')->nullable();
            $table->unsignedBigInteger('numerator_unit_concept_id')->nullable();
            $table->double('denominator_value')->nullable();
            $table->unsignedBigInteger('denominator_unit_concept_id')->nullable();
            $table->unsignedInteger('box_size')->nullable();
            $table->date('valid_start_date');
            $table->date('valid_end_date');
            $table->string('invalid_reason', 1)->nullable();

            $table->primary(['drug_concept_id', 'ingredient_concept_id']);
            $table->index('ingredient_concept_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drug_strength');
    }
};
