<?php

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Support\PostgresSearch;
use App\Traits\UUID;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes, UUID;

    /**
     * SoftDeletes tidak pernah mengeluarkan SQL DELETE, jadi cascade dari
     * stores/buyers ke products, transactions, store_balance_histories dan
     * withdrawals tidak pernah terpicu -- hapus akun cukup menandai
     * deleted_at. Query normal (login, Auth::user(), resolusi token
     * Sanctum) otomatis menyembunyikan baris ini lewat global scope
     * bawaan Eloquent, jadi akun langsung tidak bisa dipakai tanpa perlu
     * guard tambahan di tiap tempat.

    /**
     * Default preferensi notifikasi (dipakai saat kolom masih null).
     */
    public const DEFAULT_NOTIFICATION_PREFS = [
        'order_updates' => true,
        'review_reminders' => true,
        'promotions' => false,
        'price_drops' => true,
        'newsletter' => false,
        'new_messages' => true,
    ];

    /**
     * Default preferensi privasi.
     */
    public const DEFAULT_PRIVACY_PREFS = [
        'profile_visible' => true,
        'show_online_status' => true,
        'show_purchase_history' => false,
    ];

    public function getProfilePictureAttribute($value)
    {
        if ($value) {
            // Check if it is an external URL (Google, etc.)
            if (str_starts_with($value, 'http')) {
                return $value;
            }

            return asset('storage/'.$value);
        }

        return null;
    }

    /**
     * What any other user may see of this one: a store's owner on the
     * storefront, the other party of a chat. Never the email, the
     * preferences or the rest of the record.
     *
     * @return array{id: string, name: string, username: ?string, profile_picture: ?string, last_seen_at: mixed}
     */
    public function publicProfile(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'profile_picture' => $this->profile_picture,
            'last_seen_at' => $this->showsOnlineStatus() ? $this->last_seen_at : null,
        ];
    }

    /**
     * The privacy setting "show online status"; on unless the user turned it off.
     */
    public function showsOnlineStatus(): bool
    {
        $prefs = (array) $this->getAttribute('privacy_prefs');

        // Read as a boolean, not compared with false: a 0 or "0" stored by an
        // older save means off too. Never saved, or no such key, means on.
        return filter_var($prefs['show_online_status'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== false;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'profile_picture',
        'name',
        'username', // Added
        'email',
        'password',
        'last_seen_at',
        'notification_prefs',
        'privacy_prefs',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = ['password', 'remember_token'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'last_seen_at' => 'datetime',
            'notification_prefs' => 'array',
            'privacy_prefs' => 'array',
        ];
    }

    public function scopeSearch($query, $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('name', PostgresSearch::likeOperator(), '%'.$search.'%')->orWhere(
                'email',
                PostgresSearch::likeOperator(),
                '%'.$search.'%',
            );
        });
    }

    public function store()
    {
        return $this->hasOne(Store::class);
    }

    public function buyer()
    {
        return $this->hasOne(Buyer::class);
    }

    public function sentMessages()
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    public function receivedMessages()
    {
        return $this->hasMany(Message::class, 'receiver_id');
    }

    public function followingStores()
    {
        return $this->belongsToMany(
            Store::class,
            'store_followers',
            'user_id',
            'store_id',
        )->withTimestamps();
    }

    /**
     * Override agar link reset password mengarah ke frontend (Vue),
     * bukan ke APP_URL backend Laravel.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    // Queued so registration does not wait on SMTP inside the HTTP request.
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    /**
     * Reserved domains (RFC 2606/6761: example.com, *.test, *.invalid, ...)
     * have no inbox; Resend rejects them with "550 Invalid to field" and the
     * queued notification ends as a permanently failed job. Routing nowhere
     * makes MailChannel skip the send for every User notification at once.
     */
    public function routeNotificationForMail(): ?string
    {
        $domain = rtrim(strtolower(substr(strrchr(trim((string) $this->email), '@') ?: '', 1)), '.');

        if (preg_match('/(^|\.)(example\.(com|net|org)|example|test|invalid|localhost)$/', $domain) === 1) {
            return null;
        }

        return $this->email;
    }
}
