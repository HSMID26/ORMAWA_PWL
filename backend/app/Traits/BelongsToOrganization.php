<?php

namespace App\Traits;

use App\Models\Organization;
use App\Models\PageView;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * @method static void addGlobalScope(\Illuminate\Database\Eloquent\Scope|\Closure $scope)
 * @method static void creating(\Closure|string $callback)
 * @method static void updating(\Closure|string $callback)
 * @mixin \Illuminate\Database\Eloquent\Model
 */
trait BelongsToOrganization
{
    /**
     * Boot trait ini untuk menambahkan Scope dan memasukkan organization_id otomatis.
     */
    protected static function bootBelongsToOrganization(): void
    {
        // 1. Terapkan Global Scope (Multi-tenant Filter)
        static::addGlobalScope(new OrganizationScope());

        // 2. Paksa organization_id tenant user saat pembuatan data baru (mencegah tenant bypass dari frontend).
        static::creating(function ($model) {
            $user = static::tenantBoundUser();

            // PageView mencatat organisasi yang DIKUNJUNGI, bukan organisasi pengunjung (AUD-H22).
            if (!$user || $model instanceof PageView) {
                return;
            }

            $model->organization_id = $user->organization_id;
        });

        // 3. Cegah non-Super-Admin memindahkan record ke tenant lain via mass assignment (AUD-H22).
        static::updating(function ($model) {
            if (!static::tenantBoundUser() || !$model->isDirty('organization_id')) {
                return;
            }

            $model->organization_id = $model->getOriginal('organization_id');
        });
    }

    /**
     * User login non-Super-Admin yang memiliki organization_id, atau null.
     */
    protected static function tenantBoundUser(): ?\App\Models\User
    {
        if (!Auth::check()) {
            return null;
        }

        /** @var \App\Models\User $user */
        $user = Auth::user();

        if (empty($user->organization_id) || $user->hasRole('Super Admin')) {
            return null;
        }

        return $user;
    }

    /**
     * Relasi ke Model Organization
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
