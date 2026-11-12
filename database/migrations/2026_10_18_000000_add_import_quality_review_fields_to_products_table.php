<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'import_quality_status')) {
                $table->string('import_quality_status', 32)->default('approved')->after('translation_status');
                $table->index('import_quality_status');
            }

            if (! Schema::hasColumn('products', 'import_quality_issues')) {
                $table->json('import_quality_issues')->nullable()->after('import_quality_status');
            }

            if (! Schema::hasColumn('products', 'import_quality_checked_at')) {
                $table->timestamp('import_quality_checked_at')->nullable()->after('import_quality_issues');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            if (Schema::hasColumn('products', 'import_quality_checked_at')) {
                $table->dropColumn('import_quality_checked_at');
            }

            if (Schema::hasColumn('products', 'import_quality_issues')) {
                $table->dropColumn('import_quality_issues');
            }

            if (Schema::hasColumn('products', 'import_quality_status')) {
                $table->dropIndex(['import_quality_status']);
                $table->dropColumn('import_quality_status');
            }
        });
    }
};
