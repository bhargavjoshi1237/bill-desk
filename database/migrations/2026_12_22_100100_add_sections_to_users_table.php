<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which screens an operator may open (see App\Enums\UserSection). Null
     * means the default set; admins always see everything.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('sections')->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('sections');
        });
    }
};
