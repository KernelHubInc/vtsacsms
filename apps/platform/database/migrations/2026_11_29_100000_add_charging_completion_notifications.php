<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_devices', function (Blueprint $table): void {
            $table->string('completion_voice', 3)->nullable();
        });
        Schema::create('charging_completion_deliveries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id');
            $table->ulid('session_id');
            $table->ulid('subject_id');
            $table->ulid('device_id');
            $table->char('installation_hash', 64);
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('available_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('attempted_at')->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestampsTz();
            $table->unique(['tenant_id', 'session_id', 'installation_hash'], 'charging_completion_once');
            $table->index(['tenant_id', 'status', 'available_at'], 'charging_completion_due');
            $table->index(['tenant_id', 'created_at', 'id'], 'charging_completion_retention');
            $table->foreign(['tenant_id', 'session_id'])->references(['tenant_id', 'id'])
                ->on('charging_sessions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('charging_completion_deliveries');
        Schema::table('notification_devices', fn (Blueprint $table) => $table->dropColumn('completion_voice'));
    }
};
