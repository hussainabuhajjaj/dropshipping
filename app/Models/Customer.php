<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Domain\Common\Models\Address;
use App\Domain\Support\Models\SupportConversation;
use App\Domain\Support\Models\SupportMessage;
use YieldStudio\LaravelExpoNotifier\Models\ExpoToken;

class Customer extends Authenticatable implements MustVerifyEmail, HasLocalePreference
{
    use HasApiTokens;
    use HasFactory;
    use SoftDeletes;
    use Notifiable;

    protected $fillable = [
        'preferred_market',
        'market_preferences',
        'first_name',
        'last_name',
        'email',
        'locale',
        'phone',
        'country_code',
        'preferred_currency',
        'preferred_language',
        'city',
        'region',
        'address_line1',
        'address_line2',
        'postal_code',
        'metadata',
        'password',
        'email_verified_at',
        'email_verification_code',
        'email_verification_expires_at',
        'phone_verified_at',
        'phone_verification_code',
        'phone_verification_expires_at',
        'remember_token',
        'marketing_opt_in',
        'email_bounced_at',
    ];

    protected $casts = [
        'market_preferences' => 'array',
        'metadata' => 'array',
        'email_verified_at' => 'datetime',
        'email_verification_expires_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'phone_verification_expires_at' => 'datetime',
        'password' => 'hashed',
        'marketing_opt_in' => 'boolean',
        'email_bounced_at' => 'datetime',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $appends = [
        'name',
    ];

    /**
     * The customer's own "delete my account" (app and website). App stores require personal data to go;
     * orders, payments and saved addresses stay (orders point to the addresses).
     */
    public function closeAccount(): void
    {
        $this->tokens()->delete();
        $this->erasePersonalData();
        $this->delete();
    }

    /** Clears the details that identify the person; an empty email also lets them sign up again later. */
    public function erasePersonalData(): void
    {
        $this->forceFill([
            'first_name' => 'Deleted customer',
            'last_name' => null,
            'email' => null,
            'phone' => null,
            'city' => null,
            'region' => null,
            'address_line1' => '', // NOT NULL on some installs
            'address_line2' => null,
            'postal_code' => null,
            'metadata' => null,
            'password' => \Illuminate\Support\Str::random(40),
            'remember_token' => null,
            'email_verification_code' => null,
            'phone_verification_code' => null,
            'marketing_opt_in' => false,
        ])->saveQuietly();
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function paymentMethods(): HasMany
    {
        return $this->hasMany(PaymentMethod::class);
    }

    public function giftCards(): HasMany
    {
        return $this->hasMany(GiftCard::class);
    }

    public function couponRedemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    public function expoTokens(): MorphMany
    {
        return $this->morphMany(ExpoToken::class, 'owner');
    }

    public function supportConversations(): HasMany
    {
        return $this->hasMany(SupportConversation::class);
    }

    public function supportMessages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'sender_customer_id');
    }

    public function getNameAttribute(): string
    {
        $name = trim($this->first_name . ' ' . ($this->last_name ?? ''));
        return $name !== '' ? $name : ($this->email ?? 'Customer');
    }

    public function scopeEmailDeliverable(Builder $query): Builder
    {
        return $query->whereNotNull('email')
            ->where('email', '!=', '')
            ->whereNull('email_bounced_at');
    }

    public function markEmailBounced(): void
    {
        $this->forceFill(['email_bounced_at' => $this->email_bounced_at ?? now()])->save();
    }

    public function canReceiveEmail(): bool
    {
        if (! is_string($this->email) || trim($this->email) === '') {
            return false;
        }

        return $this->email_bounced_at === null;
    }

    public function setNameAttribute(?string $value): void
    {
        $value = trim((string) $value);
        if ($value === '') {
            $this->attributes['first_name'] = null;
            $this->attributes['last_name'] = null;
            return;
        }

        $parts = preg_split('/\s+/', $value);
        $first = array_shift($parts);
        $last = $parts ? implode(' ', $parts) : null;

        $this->attributes['first_name'] = $first;
        $this->attributes['last_name'] = $last;
    }

    protected static function booted(): void
    {
        static::creating(function (self $customer): void {
            if (! array_key_exists('address_line1', $customer->getAttributes()) || $customer->address_line1 === null) {
                $customer->address_line1 = '';
            }
        });

        static::saved(function (self $customer): void {
            // Guest orders hold an address and phone, so the email must be proven before they are linked.
            if (! $customer->email_verified_at
                || ! ($customer->wasRecentlyCreated || $customer->wasChanged('email_verified_at'))) {
                return;
            }

            try {
                app(\App\Domain\Orders\Services\LinkGuestOrdersService::class)
                    ->linkByEmail((string) $customer->email, (int) $customer->id, null);
            } catch (\Throwable $e) {
                // Swallow exceptions to avoid blocking registration flow
            }
        });
    }

    public function preferredLocale(): string
    {
        return $this->preferred_language ?: $this->locale ?: app()->getLocale();
    }
}
