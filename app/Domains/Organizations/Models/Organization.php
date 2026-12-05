<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Concerns\HasSlug;
use App\Domains\Platform\Models\Setting;
use App\Domains\Sales\Models\Customer;
use App\Domains\Sales\Models\Order;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Represents an organization (tenant) in the multi-tenant system.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $city
 * @property string|null $state
 * @property string|null $zip
 * @property string|null $country
 * @property string|null $currency
 * @property string|null $timezone
 * @property string|null $date_format
 * @property string|null $time_format
 * @property bool $is_active
 * @property bool $portal_enabled
 * @property array|null $settings
 * @property string|null $marketplace_token
 * @property array{name?: string, email?: string, connected_at?: string}|null $marketplace_account
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Domains\Organizations\Models\User[] $users
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Domains\Catalog\Models\Product[] $products
 */
class Organization extends Model
{
    use HasFactory, SoftDeletes, HasSlug;

    protected static function newFactory(): OrganizationFactory
    {
        return OrganizationFactory::new();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'slug',
        'description',
        'email',
        'phone',
        'address',
        'city',
        'state',
        'zip',
        'country',
        'currency',
        'timezone',
        'date_format',
        'time_format',
        'is_active',
        'portal_enabled',
        'settings',
    ];

    /**
     * The marketplace API token is a bearer credential for the organization's
     * inventoros.com account; it is never serialized to the browser.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'marketplace_token',
        'logo_path',
    ];

    protected $appends = ['logo_url'];

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path
            ? route('organization.logo', ['organization' => $this->id, 'v' => sha1($this->logo_path)], absolute: false)
            : null;
    }

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'portal_enabled' => 'boolean',
            'settings' => 'array',
            'marketplace_token' => 'encrypted',
            'marketplace_account' => 'array',
        ];
    }

    /**
     * No organization scope for Organization model (global uniqueness).
     *
     * @return string|null
     */
    protected function getSlugScopeColumn(): ?string
    {
        return null;
    }

    /**
     * Get the users for the organization.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<\App\Domains\Organizations\Models\User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Get the products for the organization.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<\App\Domains\Catalog\Models\Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * The organization's base currency (upper-case ISO 4217): the default for
     * its orders and products, falling back to the app-wide default.
     */
    public function baseCurrency(): string
    {
        return self::normaliseCurrency($this->currency);
    }

    /**
     * The base currency of the organization with this id.
     */
    public static function currencyFor(?int $organizationId): string
    {
        $currency = $organizationId === null ? null : static::query()->whereKey($organizationId)->value('currency');

        return self::normaliseCurrency($currency);
    }

    private static function normaliseCurrency(?string $currency): string
    {
        $currency = trim((string) $currency);

        return strtoupper($currency !== '' ? $currency : (string) config('currencies.default', 'USD'));
    }

    /**
     * Scope a query to only include active organizations.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
