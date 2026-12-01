<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            // How often the amount comes up: "1m" monthly (the old meaning), "1w"/"2w" every
            // n weeks, "3m"/"6m"/"12m" every n months. For anything but monthly, `amount`
            // is one payment and `due_on` is any one payment date to count from.
            $table->string('frequency', 4)->default('1m')->after('amount');
            $table->date('due_on')->nullable()->after('frequency');
        });
    }

    public function down(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->dropColumn(['frequency', 'due_on']);
        });
    }
};
