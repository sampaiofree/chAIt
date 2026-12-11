<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('external_webhook_id')->constrained()->cascadeOnDelete();
            // IDs and payloads may contain secrets; persist only their digests.
            $table->string('event_key', 64);
            $table->string('payload_hash', 64);
            $table->unsignedBigInteger('receipt_id');
            $table->json('result')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['workspace_id', 'external_webhook_id', 'event_key'], 'external_webhook_events_identity_unique');
        });
        Schema::table('external_webhook_receipts', function (Blueprint $table) {
            $table->boolean('duplicate')->default(false);
            $table->unsignedBigInteger('original_receipt_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('external_webhook_receipts', function (Blueprint $table) {
            $table->dropColumn(['duplicate', 'original_receipt_id']);
        });
        Schema::dropIfExists('external_webhook_events');
    }
};
