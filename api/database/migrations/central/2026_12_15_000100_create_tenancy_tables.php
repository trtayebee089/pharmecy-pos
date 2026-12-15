<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Platform (central) database: one row per pharmacy, the hosts that reach it, and
 * the platform-wide login directory (phone/email → pharmacy). Passwords stay in
 * each pharmacy's own database.
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->create('tenants', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name');
            // provisioning | trial | active | past_due | suspended | cancelled | provisioning_failed
            $t->string('status', 30)->default('provisioning')->index();
            $t->string('database', 100)->nullable()->unique();
            $t->string('owner_name')->nullable();
            $t->string('owner_email')->nullable();
            $t->string('owner_phone', 20)->nullable();
            $t->timestamp('trial_ends_at')->nullable();
            $t->text('provisioning_error')->nullable();
            $t->timestamps();
        });

        Schema::connection('central')->create('domains', function (Blueprint $t) {
            $t->id();
            $t->string('host')->unique();
            $t->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
        });

        Schema::connection('central')->create('tenant_logins', function (Blueprint $t) {
            $t->id();
            $t->string('login')->unique(); // lower-cased email or 01XXXXXXXXX phone
            $t->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('kind', 10); // staff | rider
            $t->unsignedBigInteger('subject_id'); // users.id or riders.id in the pharmacy's database
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->index(['tenant_id', 'kind', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('tenant_logins');
        Schema::connection('central')->dropIfExists('domains');
        Schema::connection('central')->dropIfExists('tenants');
    }
};
