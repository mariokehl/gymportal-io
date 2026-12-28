<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether this booking got the free rest of the month. A member who booked
     * the add-on before pays from the first day, so the add-on's own trial
     * setting is not enough. Null falls back to that setting, which keeps
     * existing bookings and those made by the studio or the widget unchanged.
     */
    public function up(): void
    {
        Schema::table('addon_membership', function (Blueprint $table) {
            $table->boolean('trial_granted')->nullable()->after('booked_at');
        });
    }

    public function down(): void
    {
        Schema::table('addon_membership', function (Blueprint $table) {
            $table->dropColumn('trial_granted');
        });
    }
};
