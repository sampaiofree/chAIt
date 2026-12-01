<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('users')->selectRaw('LOWER(email)')->groupByRaw('LOWER(email)')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Existem e-mails equivalentes no Chait. Resolva os conflitos antes de criar os ambientes.');
        }

        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('kind');
            $table->string('name');
            $table->string('domain')->nullable()->unique();
            $table->foreignId('principal_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('logo_path')->nullable();
            $table->string('favicon_path')->nullable();
            $table->string('support_email')->nullable();
            $table->text('terms_url')->nullable();
            $table->text('privacy_url')->nullable();
            $table->text('smtp_settings')->nullable();
            $table->timestamps();
        });

        $platform = DB::table('tenants')->insertGetId([
            'kind' => 'platform', 'name' => 'chAIt', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['users', 'workspaces', 'password_reset_tokens'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete());
            DB::table($name)->update(['tenant_id' => $platform]);
            Schema::table($name, fn (Blueprint $table) => $table->unsignedBigInteger('tenant_id')->nullable(false)->change());
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropUnique('users_email_unique'));
        DB::statement('CREATE UNIQUE INDEX users_tenant_email_unique ON users (tenant_id, LOWER(email))');
        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->dropPrimary();
            $table->primary(['tenant_id', 'email']);
        });
    }

    public function down(): void
    {
        if (DB::table('tenants')->where('kind', 'agency')->exists()) {
            throw new RuntimeException('Não reverta a autenticação após criar agências. Use uma versão compatível ou restauração coordenada do backup.');
        }
        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->dropPrimary();
            $table->primary('email');
        });
        DB::statement('DROP INDEX users_tenant_email_unique');
        Schema::table('users', fn (Blueprint $table) => $table->unique('email'));
        foreach (['password_reset_tokens', 'workspaces', 'users'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('tenant_id'));
        }
        Schema::dropIfExists('tenants');
    }
};
