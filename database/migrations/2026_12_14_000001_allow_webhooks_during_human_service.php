<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_webhooks', fn (Blueprint $table) => $table->boolean('allow_during_human_service')->default(false));
    }

    public function down(): void
    {
        Schema::table('external_webhooks', fn (Blueprint $table) => $table->dropColumn('allow_during_human_service'));
    }
};
