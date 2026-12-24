<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archive_checkpoints', function (Blueprint $table): void {
            $table->string('provider_receipt_id', 500)->nullable()->after('object_version_id');
            $table->text('provider_receipt')->nullable()->after('provider_receipt_id');
            $table->string('provider_signature_sha256', 64)->nullable()->after('provider_receipt');
            $table->timestamp('provider_verified_at')->nullable()->after('provider_signature_sha256');
        });
    }

    public function down(): void
    {
        Schema::table('archive_checkpoints', function (Blueprint $table): void {
            $table->dropColumn([
                'provider_receipt_id', 'provider_receipt',
                'provider_signature_sha256', 'provider_verified_at',
            ]);
        });
    }
};
