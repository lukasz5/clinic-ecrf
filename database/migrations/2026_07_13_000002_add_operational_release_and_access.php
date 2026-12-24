<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studies', function (Blueprint $table): void {
            $table->json('release_checklist')->nullable()->after('settings');
            $table->timestamp('released_at')->nullable()->after('release_checklist');
            $table->foreignId('released_by')->nullable()->after('released_at')
                ->constrained('users')->nullOnDelete();
            $table->text('title')->change();
        });

        Schema::table('study_sites', function (Blueprint $table): void {
            $table->json('activation_checklist')->nullable()->after('settings');
            $table->timestamp('activated_at')->nullable()->after('activation_checklist');
            $table->foreignId('activated_by')->nullable()->after('activated_at')
                ->constrained('users')->nullOnDelete();
        });

        Schema::table('study_memberships', function (Blueprint $table): void {
            $table->foreignId('training_confirmed_by')->nullable()->after('training_confirmed_at')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('training_expires_at')->nullable()->after('training_confirmed_by');
        });

        Schema::table('safety_events', function (Blueprint $table): void {
            $table->text('term')->change();
        });

        Schema::create('user_invitations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('email');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'email']);
            $table->index(['expires_at', 'accepted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_invitations');

        Schema::table('safety_events', function (Blueprint $table): void {
            $table->string('term')->change();
        });

        Schema::table('study_memberships', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('training_confirmed_by');
            $table->dropColumn('training_expires_at');
        });

        Schema::table('study_sites', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('activated_by');
            $table->dropColumn(['activation_checklist', 'activated_at']);
        });

        Schema::table('studies', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('released_by');
            $table->dropColumn(['release_checklist', 'released_at']);
            $table->string('title')->change();
        });
    }
};
