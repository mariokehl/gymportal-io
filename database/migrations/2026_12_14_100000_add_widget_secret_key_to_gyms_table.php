<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Secret key for the server-to-server widget REST API. Only its SHA-256
     * hash is stored; the plain key is shown to the operator once.
     */
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->string('widget_secret_key_hash', 64)->nullable()->unique()->after('api_key_generated_at');
            $table->string('widget_secret_key_last4', 4)->nullable()->after('widget_secret_key_hash');
            $table->timestamp('widget_secret_key_generated_at')->nullable()->after('widget_secret_key_last4');
        });
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->dropUnique(['widget_secret_key_hash']);
            $table->dropColumn(['widget_secret_key_hash', 'widget_secret_key_last4', 'widget_secret_key_generated_at']);
        });
    }
};
