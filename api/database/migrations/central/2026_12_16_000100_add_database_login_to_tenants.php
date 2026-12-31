<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A pharmacy's own database login, for hosting that gives each database its own MySQL user. */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        Schema::connection('central')->table('tenants', function (Blueprint $t) {
            $t->string('db_username', 100)->nullable()->after('database');
            $t->text('db_password')->nullable()->after('db_username'); // encrypted with the app key
        });
    }

    public function down(): void
    {
        Schema::connection('central')->table('tenants', function (Blueprint $t) {
            $t->dropColumn(['db_username', 'db_password']);
        });
    }
};
