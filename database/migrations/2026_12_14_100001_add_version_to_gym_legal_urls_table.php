<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Version label and validity date of a legal text, referenced by the
     * consent log of online contracts.
     */
    public function up(): void
    {
        Schema::table('gym_legal_urls', function (Blueprint $table) {
            $table->string('version', 50)->nullable()->after('url');
            $table->date('valid_from')->nullable()->after('version');
        });
    }

    public function down(): void
    {
        Schema::table('gym_legal_urls', function (Blueprint $table) {
            $table->dropColumn(['version', 'valid_from']);
        });
    }
};
