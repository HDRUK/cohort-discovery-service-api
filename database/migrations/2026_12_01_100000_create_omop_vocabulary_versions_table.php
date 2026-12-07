<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('omop_vocabulary_versions', function (Blueprint $table) {
            $table->id();
            $table->string('label');
            $table->string('source', 16);
            $table->string('status', 16)->index();
            $table->string('previous_status', 16)->nullable();
            $table->string('phase', 16)->nullable();
            $table->string('cdm_version', 16);
            $table->string('database_name')->nullable();
            $table->string('source_disk')->nullable();
            $table->string('source_prefix')->nullable();
            $table->json('files')->nullable();
            $table->json('options')->nullable();
            $table->string('load_method', 16)->nullable();
            $table->string('athena_release')->nullable();
            $table->json('row_counts')->nullable();
            $table->json('vocabularies')->nullable();
            $table->json('warnings')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('omop_vocabulary_versions');
    }
};
