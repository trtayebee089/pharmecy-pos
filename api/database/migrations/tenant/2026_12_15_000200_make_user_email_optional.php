<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Staff sign in with phone or email (platform login directory): a user needs at
 * least one of them, so email becomes optional. It stays unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('email')->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('email')->nullable(false)->change());
    }
};
