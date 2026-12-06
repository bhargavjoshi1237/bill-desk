<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Opening balance of each portal / account at the start of a day, as
     * typed in by staff (the "DAILY BALANCE REPORT" sheet).
     */
    public function up(): void
    {
        Schema::create('daily_balances', function (Blueprint $table) {
            $table->id();
            $table->date('balance_date')->index();
            $table->string('name', 100);
            $table->decimal('amount', 14, 2);
            $table->string('note')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_balances');
    }
};
