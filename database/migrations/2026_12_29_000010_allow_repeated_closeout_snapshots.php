<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A closeout summary describes one state of the study. When that state changes
 * before the database is locked, a new summary has to be prepared; the earlier
 * ones stay as they were and the attempt number shows which one counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_closeout_snapshots', function (Blueprint $table): void {
            $table->unsignedInteger('attempt')->default(1);
        });
        Schema::table('study_closeout_snapshots', function (Blueprint $table): void {
            $table->unique(['study_id', 'lock_generation', 'attempt'], 'study_closeout_attempt_unique');
            $table->dropUnique('study_closeout_generation_unique');
        });
    }

    public function down(): void
    {
        Schema::table('study_closeout_snapshots', function (Blueprint $table): void {
            $table->unique(['study_id', 'lock_generation'], 'study_closeout_generation_unique');
            $table->dropUnique('study_closeout_attempt_unique');
        });
        Schema::table('study_closeout_snapshots', function (Blueprint $table): void {
            $table->dropColumn('attempt');
        });
    }
};
