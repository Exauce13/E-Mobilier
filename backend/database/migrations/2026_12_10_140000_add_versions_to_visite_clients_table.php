<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visite_clients', function (Blueprint $table) {
            if (! Schema::hasColumn('visite_clients', 'schedule_version')) {
                $table->unsignedInteger('schedule_version')->default(1)->after('scheduled_date');
            }
            if (! Schema::hasColumn('visite_clients', 'assignment_version')) {
                $table->unsignedInteger('assignment_version')->default(1)->after('chef_zone_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('visite_clients', function (Blueprint $table) {
            $cols = array_filter(['schedule_version', 'assignment_version'], fn (string $c) => Schema::hasColumn('visite_clients', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
