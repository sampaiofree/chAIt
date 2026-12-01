<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->boolean('must_change_password')->default(false));
        Schema::create('agency_registration_webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('status')->default('test');
            $table->text('secret');
            $table->char('secret_hash', 64)->unique();
            $table->json('mappings')->default('{}');
            $table->json('phone_parts')->default('[]');
            $table->json('condition')->nullable();
            $table->json('payload_fields')->default('[]');
            $table->text('sample_payload')->nullable();
            $table->timestamp('capture_until')->nullable();
            $table->timestamp('sample_received_at')->nullable();
            $table->timestamps();
        });
        Schema::create('agency_registration_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('webhook_id')->constrained('agency_registration_webhooks')->restrictOnDelete();
            $table->string('external_id', 255);
            $table->string('email');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('user_created');
            $table->timestamps();
            $table->unique(['webhook_id', 'external_id'], 'agency_registration_operation_unique');
        });
        Schema::create('agency_access_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('operation_id')->unique()->constrained('agency_registration_operations')->restrictOnDelete();
            $table->string('kind');
            $table->string('status')->default('pending');
            $table->text('temporary_password')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable()->index();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestamps();
        });
        Schema::create('agency_registration_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('webhook_id')->constrained('agency_registration_webhooks')->restrictOnDelete();
            $table->foreignId('operation_id')->nullable()->constrained('agency_registration_operations')->nullOnDelete();
            $table->string('status');
            $table->string('error_code')->nullable();
            $table->json('errors')->nullable();
            $table->timestamps();
            $table->index(['webhook_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_registration_receipts');
        Schema::dropIfExists('agency_access_deliveries');
        Schema::dropIfExists('agency_registration_operations');
        Schema::dropIfExists('agency_registration_webhooks');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('must_change_password'));
    }
};
