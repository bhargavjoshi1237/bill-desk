<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Daily balance lines can now also be a customer's advance (money they
     * left with us) or a due (money they owe), typed in by hand next to the
     * portal / account balances. Existing lines are all balances.
     */
    public function up(): void
    {
        Schema::table('daily_balances', function (Blueprint $table) {
            $table->string('kind', 20)->default('balance')->after('balance_date');
        });
    }

    public function down(): void
    {
        Schema::table('daily_balances', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
