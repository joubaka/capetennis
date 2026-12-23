<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class EventConvenor extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        $guard = function (self $director) {
            if (EventPayout::where('convenor_id', $director->id)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['convenor' => 'This director has recorded payments and must remain attached to the event.']);
            }
            if (self::query()->whereKey($director->id)->withProtectedExpenseAttribution()->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['convenor' => 'This director must remain attached to preserve finalized or individually reimbursed expense records.']);
            }
        };
        static::deleting($guard);
        static::updating(function (self $director) use ($guard) {
            if ($director->isDirty(['user_id', 'event_id']) || ($director->isDirty('role') && ($director->role === 'score-keeper' || $director->getOriginal('role') === 'score-keeper'))) {
                $guard($director);
            }
        });
    }

    public function scopeWithProtectedExpenseAttribution(Builder $query): Builder
    {
        return $query->whereHas('expenses', fn (Builder $expenses) => $expenses
            ->where(fn (Builder $evidence) => $evidence->whereNotNull('reimbursed_at')
                ->orWhereHas('event', fn (Builder $event) => $event->whereNotNull('expenses_finalized_at'))));
    }

    protected $fillable = [
        'event_id',
        'user_id',
        'venue_id',
        'role',
        'profit_share_pct',
        'starts_at',
        'expires_at',
    ];

    protected $casts = [
        'profit_share_pct' => 'decimal:2',
        'starts_at'        => 'datetime',
        'expires_at'       => 'datetime',
    ];

    /* ------------------------------------------------------------------ */
    /*  RELATIONSHIPS                                                     */
    /* ------------------------------------------------------------------ */

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function event()
    {
        return $this->belongsTo(Event::class, 'event_id', 'id');
    }

    public function venue()
    {
        return $this->belongsTo(Venue::class);
    }

    // Legacy alias
    public function events()
    {
        return $this->event();
    }

    /**
     * Expenses paid by this convenor.
     */
    public function expenses()
    {
        return $this->hasMany(EventExpense::class, 'paid_by_convenor_id');
    }

    /* ------------------------------------------------------------------ */
    /*  SCOPES                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Only convenors whose window is currently active.
     */
    public function scopeActive($query)
    {
        $now = Carbon::now();

        return $query->where(function ($q) use ($now) {
            $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
        })->where(function ($q) use ($now) {
            $q->whereNull('expires_at')->orWhere('expires_at', '>=', $now);
        });
    }

    /* ------------------------------------------------------------------ */
    /*  HELPERS                                                           */
    /* ------------------------------------------------------------------ */

    public function isHoof(): bool
    {
        return $this->role === 'hoof';
    }

    public function isHulp(): bool
    {
        return $this->role === 'hulp';
    }

    /**
     * Is this convenor assignment currently active?
     */
    public function isActive(): bool
    {
        $now = Carbon::now();

        if ($this->starts_at && $now->lt($this->starts_at)) {
            return false;
        }

        if ($this->expires_at && $now->gt($this->expires_at)) {
            return false;
        }

        return true;
    }

    /**
     * Human-readable time remaining, e.g. "2d 4h 15m".
     * Returns null when no expiry is set or already expired.
     */
    public function timeRemaining(): ?string
    {
        if (!$this->expires_at) {
            return null;
        }

        $now = Carbon::now();

        if ($now->gte($this->expires_at)) {
            return 'Expired';
        }

        $diff = $now->diff($this->expires_at);

        $parts = [];
        if ($diff->days > 0) {
            $parts[] = $diff->days . 'd';
        }
        if ($diff->h > 0) {
            $parts[] = $diff->h . 'h';
        }
        if ($diff->i > 0) {
            $parts[] = $diff->i . 'm';
        }

        return implode(' ', $parts) ?: '< 1m';
    }
}
