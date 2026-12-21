<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Log of the legal texts (terms, withdrawal policy, privacy policy) that
     * were accepted or shown when a contract was concluded online.
     */
    public function up(): void
    {
        Schema::create('contract_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('widget_registration_id')->nullable();
            $table->string('channel', 20);
            $table->boolean('explicit')->default(false);
            $table->json('documents');
            $table->timestamp('accepted_at', 6);
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();

            $table->index(['gym_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_consents');
    }
};
