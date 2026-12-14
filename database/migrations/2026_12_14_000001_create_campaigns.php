<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $t) {
            $t->timestamp('campaign_authorized_at')->nullable();
            $t->string('campaign_authorization_source')->nullable();
            $t->timestamp('campaign_opted_out_at')->nullable();
        });
        Schema::create('campaigns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('name', 120);
            $t->unsignedBigInteger('flow_id');
            $t->unsignedBigInteger('flow_version_id')->nullable();
            $t->json('filters');
            $t->string('confirmation_key', 64);
            $t->string('configuration_hash', 64);
            $t->unsignedInteger('interval_min_seconds');
            $t->unsignedInteger('interval_max_seconds');
            $t->string('window_start', 5);
            $t->string('window_end', 5);
            $t->string('timezone', 64);
            $t->boolean('interrupt_active_flow')->default(false);
            $t->string('status', 32);
            $t->string('blocked_reason')->nullable();
            $t->unsignedInteger('operational_attempts')->default(0);
            $t->boolean('owns_slot')->default(false);
            foreach (['scheduled_at', 'confirmed_at', 'next_dispatch_at', 'started_at', 'finished_at', 'paused_at', 'archived_at'] as $c) {
                $t->timestamp($c)->nullable();
            }
            $t->timestamps();
            $t->unique(['workspace_id', 'confirmation_key']);
            $t->index(['workspace_id', 'status', 'scheduled_at']);
        });
        DB::statement('CREATE UNIQUE INDEX campaigns_one_slot_per_workspace ON campaigns (workspace_id) WHERE owns_slot = true');
        Schema::create('campaign_leads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lead_id');
            $t->string('status', 32)->default('pending');
            $t->string('reason_code')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedBigInteger('execution_id')->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
            $t->unique(['campaign_id', 'lead_id']);
            $t->index(['campaign_id', 'status', 'id']);
        });
        Schema::table('flow_executions', function (Blueprint $t) {
            $t->unsignedBigInteger('campaign_lead_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('flow_executions', fn (Blueprint $t) => $t->dropColumn('campaign_lead_id'));
        Schema::dropIfExists('campaign_leads');
        Schema::dropIfExists('campaigns');
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn(['campaign_authorized_at', 'campaign_authorization_source', 'campaign_opted_out_at']));
    }
};
