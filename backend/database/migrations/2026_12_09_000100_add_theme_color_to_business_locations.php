<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_locations', function (Blueprint $t) {
            // Brand colour (#RRGGBB) set by the platform super admin; NULL = default green.
            $t->string('theme_color', 7)->nullable()->after('invoice_prefix');
        });
    }

    public function down(): void
    {
        Schema::table('business_locations', function (Blueprint $t) {
            $t->dropColumn('theme_color');
        });
    }
};
