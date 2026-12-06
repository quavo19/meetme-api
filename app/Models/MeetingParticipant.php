<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingParticipant extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = ['meeting_id', 'user_id', 'identity', 'display_name', 'access_token_hash', 'access_token_expires_at', 'joined_at', 'left_at'];

    protected $hidden = ['access_token_hash', 'access_token_expires_at'];

    protected function casts(): array
    {
        return ['joined_at' => 'immutable_datetime', 'left_at' => 'immutable_datetime', 'access_token_expires_at' => 'immutable_datetime'];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
