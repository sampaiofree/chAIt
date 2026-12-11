<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('phone_number_id')->nullable()->change();
            $table->foreignId('uazapi_connection_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('external_message_id', 191)->nullable();
            $table->string('provider_message_id', 191)->nullable();
            $table->string('track_id', 191)->nullable();
            $table->text('body')->nullable();
            $table->unique(['uazapi_connection_id', 'thread_id', 'external_message_id'], 'messages_external_identity');
            $table->unique(['uazapi_connection_id', 'thread_id', 'provider_message_id'], 'messages_provider_identity');
            $table->unique(['uazapi_connection_id', 'thread_id', 'track_id'], 'messages_track_identity');
            $table->index(['workspace_id', 'thread_id', 'sent_at', 'id'], 'messages_history_cursor');
        });
        Schema::table('uazapi_connections', function (Blueprint $table) {
            $table->string('provider_availability', 16)->default('unknown');
            $table->timestamp('state_confirmed_at', 6)->nullable();
            $table->unsignedBigInteger('state_revision')->default(0);
        });
        DB::table('uazapi_connections')->update(['state_confirmed_at' => DB::raw('provider_checked_at')]);
    }

    // Deliberately preserve captured history during application rollback.
    public function down(): void {}
};
