<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** System log remarks: a short note on an entry (e.g. "Fixed in 1.4"), who wrote it and when. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_logs', function (Blueprint $table) {
            $table->string('remark', 500)->nullable();
            $table->foreignId('remark_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('remark_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('system_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('remark_by');
            $table->dropColumn(['remark', 'remark_at']);
        });
    }
};
