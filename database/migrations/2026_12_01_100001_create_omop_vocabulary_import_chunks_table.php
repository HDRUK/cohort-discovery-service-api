<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('omop_vocabulary_import_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('omop_vocabulary_versions')->cascadeOnDelete();
            $table->string('phase', 16);
            $table->string('table_name', 64);
            $table->string('file')->nullable();
            $table->unsignedBigInteger('range_start')->nullable();
            $table->unsignedBigInteger('range_end')->nullable();
            $table->string('status', 16);
            $table->unsignedBigInteger('rows_loaded')->default(0);
            $table->unsignedInteger('malformed_rows')->default(0);
            $table->json('malformed_samples')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['version_id', 'phase', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('omop_vocabulary_import_chunks');
    }
};
