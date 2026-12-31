<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A sale return entered by mistake can be voided; it stays on record. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_returns', function (Blueprint $t) {
            $t->string('status', 10)->default('posted'); // posted | void
            $t->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_returns', function (Blueprint $t) {
            $t->dropConstrainedForeignId('voided_by');
            $t->dropColumn(['status', 'voided_at', 'void_reason']);
        });
    }
};
