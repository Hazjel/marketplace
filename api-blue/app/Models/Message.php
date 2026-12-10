<?php

namespace App\Models;

use App\Traits\UUID;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    use HasFactory, UUID;

    protected $fillable = [
        'sender_id',
        'receiver_id',
        'message',
        'is_read',
        'is_ai_reply',
    ];

    protected $casts = [
        'is_read' => 'boolean',
        'is_ai_reply' => 'boolean',
    ];

    /**
     * A serialized message goes to the other party (the chat endpoints, the
     * MessageSent broadcast), so both users appear in their public shape and
     * not as the full record with email and preferences.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $message = parent::toArray();

        foreach (['sender', 'receiver'] as $party) {
            if ($this->relationLoaded($party)) {
                $user = $this->getRelation($party);
                $message[$party] = $user instanceof User ? $user->publicProfile() : null;
            }
        }

        return $message;
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'receiver_id');
    }
}
