<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_http_secrets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('flow_id')->constrained()->cascadeOnDelete();
            $table->uuid('tool_id');
            $table->string('header_key');
            $table->text('value');
            $table->timestamps();
        });
        Schema::table('ai_session_actions', function (Blueprint $table) {
            $table->string('http_fingerprint', 64)->nullable();
            $table->string('http_call_hash', 64)->nullable();
            $table->text('http_output')->nullable();
            $table->timestamp('http_output_expires_at')->nullable();
            $table->index(['ai_session_id', 'http_fingerprint']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_session_actions', function (Blueprint $table) {
            $table->dropIndex(['ai_session_id', 'http_fingerprint']);
            $table->dropColumn(['http_fingerprint', 'http_call_hash', 'http_output', 'http_output_expires_at']);
        });
        Schema::dropIfExists('ai_http_secrets');
    }
};
