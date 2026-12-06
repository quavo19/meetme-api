<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meetings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('host_id')->constrained('users')->restrictOnDelete();
            $table->string('code', 11)->unique();
            $table->string('title', 100)->nullable();
            $table->string('status', 20)->default('waiting')->index();
            $table->string('livekit_room_sid')->nullable()->unique();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->timestampsTz();
        });
        Schema::create('meeting_participants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('meeting_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('identity')->unique();
            $table->string('display_name', 80);
            $table->string('access_token_hash', 64)->unique();
            $table->timestampTz('access_token_expires_at');
            $table->timestampTz('joined_at')->nullable();
            $table->timestampTz('left_at')->nullable();
            $table->timestampsTz();
            $table->index(['meeting_id', 'user_id']);
        });
        Schema::create('chat_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('meeting_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('participant_id')->constrained('meeting_participants')->cascadeOnDelete();
            $table->uuid('client_id');
            $table->text('body');
            $table->timestampsTz();
            $table->unique(['participant_id', 'client_id']);
            $table->index(['meeting_id', 'created_at', 'id']);
        });
        Schema::create('livekit_webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('event_id')->unique();
            $table->string('event_type');
            $table->timestampTz('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('livekit_webhook_events');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('meeting_participants');
        Schema::dropIfExists('meetings');
    }
};
