<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications_internes', function (Blueprint $table) {
            if (! Schema::hasColumn('notifications_internes', 'idempotency_key')) {
                $table->string('idempotency_key', 128)->nullable()->unique()->after('type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('notifications_internes', function (Blueprint $table) {
            if (Schema::hasColumn('notifications_internes', 'idempotency_key')) {
                $table->dropUnique(['idempotency_key']);
                $table->dropColumn('idempotency_key');
            }
        });
    }
};
