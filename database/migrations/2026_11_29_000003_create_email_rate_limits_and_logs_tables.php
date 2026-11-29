<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per fixed hourly window. `reserved` counts every slot consumed in
        // the window (in-flight, sent, or uncertain); it is only ever changed with
        // atomic conditional UPDATEs, so concurrent workers cannot exceed the limit.
        Schema::create('email_rate_limits', function (Blueprint $table): void {
            $table->id();
            $table->dateTime('window_start')->unique();
            $table->unsignedInteger('reserved')->default(0);
            $table->timestamps();
        });

        // One row per outgoing e-mail attempt that reached the transport.
        Schema::create('email_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('mailer', 100);
            $table->string('type', 100)->nullable();
            $table->string('subject')->nullable();
            $table->text('recipients')->nullable();
            $table->string('idempotency_key', 150)->nullable()->index();
            // reserved | sent | failed | uncertain | duplicate
            $table->string('status', 20);
            // Whether this attempt still occupies a slot in its window.
            $table->boolean('counted')->default(true);
            $table->dateTime('window_start')->nullable();
            $table->string('message_id')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'window_start']);
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_logs');
        Schema::dropIfExists('email_rate_limits');
    }
};
