<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AIT-027: student answer papers reuse stored_files (private disk, isolated
 * inspection, malware scanning) with the new purpose "answer_paper".
 * Additive: the CHECK constraint is widened; rollback narrows it again and
 * refuses to run while answer papers exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE stored_files DROP CHECK chk_stored_files_purpose');
        DB::statement("ALTER TABLE stored_files ADD CONSTRAINT chk_stored_files_purpose CHECK (purpose IN ('question_paper', 'model_answer', 'reference', 'answer_paper'))");
    }

    public function down(): void
    {
        if (DB::table('stored_files')->where('purpose', 'answer_paper')->exists()) {
            throw new RuntimeException('Answer papers exist; remove submissions before rolling back.');
        }

        DB::statement('ALTER TABLE stored_files DROP CHECK chk_stored_files_purpose');
        DB::statement("ALTER TABLE stored_files ADD CONSTRAINT chk_stored_files_purpose CHECK (purpose IN ('question_paper', 'model_answer', 'reference'))");
    }
};
