<?php

namespace App\Models;

use Bavix\Wallet\Traits\HasWallet;
use Bavix\Wallet\Interfaces\Wallet;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;

use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Rappasoft\LaravelAuthenticationLog\Traits\AuthenticationLoggable;

class User extends Authenticatable
{
    protected static function booted(): void
    {
        static::deleting(function (self $user) {
            if (EventPayout::where('recipient_user_id', $user->id)->whereIn('purpose', ['expense_reimbursement', 'director_payment'])->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['user' => 'This account has recorded event director payments and must be retained for reconciliation.']);
            }
            if (EventConvenor::where('user_id', $user->id)->withProtectedExpenseAttribution()->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['user' => 'This account must be retained to preserve finalized or individually reimbursed expense records.']);
            }
        });
    }

    use HasApiTokens;
    use HasFactory;
    use HasProfilePhoto;
    use Notifiable;
    use TwoFactorAuthenticatable;
    use HasRoles;
    use Notifiable, AuthenticationLoggable;


    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
  protected $fillable = [
    'name',
    'email',
    'password',

    'userName',
    'userSurname',
    'cell_nr',
    'userType',
    'image',
    'wallet_id',
    'priviledge',
  ];




  /**
   * The attributes that should be hidden for serialization.
   *
   * @var array<int, string>
   */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'profile_photo_url',

    ];

    function events()
    {
        return $this->hasMany(Event::class, 'admin', 'id');
    }

    /**
     * Events this account is explicitly assigned to administer.
     *
     * Keep this separate from the legacy events.admin relationship above:
     * event_admins is the canonical source used by event-scoped authorization.
     */
    public function adminEvents(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_admins')
            ->withTimestamps();
    }
    function orders()
    {
        return $this->hasMany(Order::class, 'id', 'user_id');
    }


    public function is_admin($event_id)
    {
        return $this->hasMany(EventAdmin::class, 'user_id', 'id')->where('event_id', $event_id)->get();
    }


  public function is_convenor($event_id): bool
  {
    return \App\Models\EventConvenor::where('user_id', $this->id)
      ->where('event_id', $event_id)
      ->active()
      ->exists();
  }

  public function is_event_score_keeper($event_id): bool
  {
    return \App\Models\EventConvenor::where('user_id', $this->id)
      ->where('event_id', $event_id)
      ->where('role', 'score-keeper')
      ->active()
      ->exists();
  }

  public function scoringVenueIdForEvent(int $eventId): ?int
  {
    $venueId = \App\Models\EventConvenor::where('user_id', $this->id)
      ->where('event_id', $eventId)
      ->where('role', 'score-keeper')
      ->active()
      ->value('venue_id');

    return $venueId === null ? null : (int) $venueId;
  }

  public function canScoreVenue(int $eventId, ?int $venueId): bool
  {
    $assignment = \App\Models\EventConvenor::where('user_id', $this->id)
      ->where('event_id', $eventId)
      ->where('role', 'score-keeper')
      ->active()
      ->first(['venue_id']);

    if (! $assignment) {
      return false;
    }

    return $assignment->venue_id === null
      || ($venueId !== null && (int) $assignment->venue_id === $venueId);
  }
  public function players()
  {
    return $this->belongsToMany(Player::class, 'user_players')
      ->withPivot('id')
      ->withTimestamps();
  }

  /**
   * Return all player IDs this user owns.
   *
   * Ownership is established via TWO paths:
   *   1. user_players pivot  — explicit link (normal registration flow)
   *   2. players.userId FK   — legacy/migrated accounts where the pivot was never populated
   *
   * Always use this method for permission checks instead of players()->pluck() alone.
   *
   * @return int[]
   */
  public function ownedPlayerIds(): array
  {
    $pivotIds  = $this->players()->pluck('players.id')->map(fn($v) => (int) $v)->toArray();
    $directIds = Player::where('userId', $this->id)->pluck('id')->map(fn($v) => (int) $v)->toArray();
    return array_unique(array_merge($pivotIds, $directIds));
  }

  public function clothingOrders()
    {
        return $this->hasMany(ClothingOrder::class, 'user_id', 'id');
    }

    /**
     * Override Jetstream's default to use the gender-neutral local avatar
     * instead of the external ui-avatars.com URL.
     */
    protected function defaultProfilePhotoUrl(): string
    {
        return asset('assets/img/avatars/default.svg');
    }

    public function wallet()
    {
        return $this->morphOne(\App\Models\Wallet::class, 'payable');
    }
  public function is_event_admin($event_id): bool
  {
    return $this->hasMany(EventAdmin::class, 'user_id', 'id')
      ->where('event_id', $event_id)
      ->exists();
  }

}
