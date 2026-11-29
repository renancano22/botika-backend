<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('status', ['sent', 'failed', 'logged', 'queued', 'sending'])->default('logged')->change();
            $table->text('sms_recipient')->nullable();
            $table->uuid('sms_batch_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        DB::table('notifications')->whereIn('status', ['queued', 'sending'])->update(['status' => 'failed']);
        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('status', ['sent', 'failed', 'logged'])->default('logged')->change();
            $table->dropIndex(['sms_batch_id']);
            $table->dropColumn(['sms_recipient', 'sms_batch_id']);
        });
    }
};
