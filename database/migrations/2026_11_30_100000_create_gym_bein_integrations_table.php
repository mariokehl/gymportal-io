<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_bein_integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // Partner API key issued by be-in support (Laravel encrypted cast)
            $table->text('api_key')->nullable();
            // be-in docs disagree on which one POST /v1/qr-code expects,
            // so both are kept and whichever is set gets sent.
            $table->string('location_id')->nullable();
            $table->string('pod_id')->nullable();
            // Minutes, be-in accepts 0.01 to 60 (0.5 = 30 seconds).
            // NULL leaves it to be-in, which defaults to 5 minutes.
            $table->decimal('validity_minutes', 5, 2)->nullable();
            $table->string('webhook_endpoint_id')->nullable();
            // HMAC secret of the webhook endpoint (Laravel encrypted cast)
            $table->text('webhook_secret')->nullable();
            // Random path segment that identifies the gym on incoming webhooks
            $table->string('webhook_token', 64)->nullable()->unique();
            $table->timestamp('last_entry_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_bein_integrations');
    }
};
