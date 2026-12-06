<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = ['meeting_id', 'participant_id', 'client_id', 'body'];

    public function participant(): BelongsTo
    {
        return $this->belongsTo(MeetingParticipant::class, 'participant_id');
    }
}
