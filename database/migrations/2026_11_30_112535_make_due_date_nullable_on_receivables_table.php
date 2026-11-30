<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Jatuh Tempo" is optional in the sales forms (validation: nullable) and
     * every view/report already handles a missing due date, but the column
     * was NOT NULL — saving a "Belum Bayar" sale without one crashed.
     */
    public function up(): void
    {
        Schema::table('receivables', function (Blueprint $table) {
            $table->date('due_date')->nullable()->change();
        });
    }

    /**
     * Fails while any receivable has no due date; fill those in first.
     */
    public function down(): void
    {
        Schema::table('receivables', function (Blueprint $table) {
            $table->date('due_date')->nullable(false)->change();
        });
    }
};
