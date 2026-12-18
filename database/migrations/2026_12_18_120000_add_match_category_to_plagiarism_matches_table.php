<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plagiarism_matches', function (Blueprint $table) {
            if (!Schema::hasColumn('plagiarism_matches', 'match_category')) {
                $table->string('match_category', 32)->default('identical')->after('match_type');
            }
            if (!Schema::hasColumn('plagiarism_matches', 'word_count')) {
                $table->unsignedInteger('word_count')->default(0)->after('end_offset');
            }
        });
    }

    public function down(): void
    {
        Schema::table('plagiarism_matches', function (Blueprint $table) {
            if (Schema::hasColumn('plagiarism_matches', 'match_category')) {
                $table->dropColumn('match_category');
            }
            if (Schema::hasColumn('plagiarism_matches', 'word_count')) {
                $table->dropColumn('word_count');
            }
        });
    }
};
