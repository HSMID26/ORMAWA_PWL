<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

class OrganizationScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (!Auth::check()) {
            return;
        }

        /** @var \App\Models\User $user */
        $user = Auth::user();

        if ($user->hasRole('Super Admin')) {
            return;
        }

        // AUD-C09: fail-closed — user non-Super-Admin tanpa organisasi tidak boleh melihat data tenant mana pun.
        if (empty($user->organization_id)) {
            $builder->whereRaw('1 = 0');
            return;
        }

        $builder->where($model->getTable() . '.organization_id', $user->organization_id);
    }
}
