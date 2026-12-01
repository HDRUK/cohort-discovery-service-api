<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('omop_vocabulary_versions', function (Blueprint $table) {
            $table->string('mode', 16)->nullable()->after('source');
            $table->foreignId('base_version_id')->nullable()->after('mode')
                ->constrained('omop_vocabulary_versions')->nullOnDelete();
            $table->foreignId('rerun_of_version_id')->nullable()->after('base_version_id')
                ->constrained('omop_vocabulary_versions')->nullOnDelete();
            $table->string('phase', 16)->nullable()->after('status');
            $table->string('source_disk')->nullable()->after('database_name');
            $table->string('source_prefix')->nullable()->after('source_disk');
            $table->json('files')->nullable()->after('source_prefix');
            $table->json('options')->nullable()->after('files');
            $table->string('load_method', 16)->nullable()->after('options');
            $table->json('vocabularies')->nullable()->after('row_counts');
        });
    }

    public function down(): void
    {
        Schema::table('omop_vocabulary_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('base_version_id');
            $table->dropConstrainedForeignId('rerun_of_version_id');
            $table->dropColumn(['mode', 'phase', 'source_disk', 'source_prefix', 'files', 'options', 'load_method', 'vocabularies']);
        });
    }
};
