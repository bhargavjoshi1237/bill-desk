<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who swiped the card and who paid the bill ("UPDAYA KONE" / "BHARYA KONE"
     * in the old sheet). The Excel import put these in the notes as
     * "Swiped by: X." / "Paid by: Y."; they are moved into the new columns.
     */
    public function up(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->string('swiped_by', 100)->nullable()->after('reference');
            $table->string('paid_by', 100)->nullable()->after('swiped_by');
        });

        DB::table('entries')
            ->where(fn ($query) => $query->where('notes', 'like', '%Swiped by:%')->orWhere('notes', 'like', '%Paid by:%'))
            // By id, not offset: each update removes the row from the filter.
            ->lazyById()
            ->each(function (object $entry): void {
                $notes = (string) $entry->notes;
                $values = [];

                foreach (['swiped_by' => 'Swiped by', 'paid_by' => 'Paid by'] as $column => $label) {
                    if (preg_match('/\s*'.$label.':\s*([^.]+)\./', $notes, $match)) {
                        $name = trim($match[1]);
                        $values[$column] = strtoupper($name) === 'NA' ? null : $name;
                        $notes = str_replace($match[0], '', $notes);
                    }
                }

                DB::table('entries')->where('id', $entry->id)->update([...$values, 'notes' => trim($notes) ?: null]);
            });
    }

    public function down(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->dropColumn(['swiped_by', 'paid_by']);
        });
    }
};
