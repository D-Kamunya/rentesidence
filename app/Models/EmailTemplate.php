<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmailTemplate extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Owner-authored templates are retired (2026-11-28): every system email is CS-styled, and an
     * owner's template text would go out under the platform's name. Any rows an owner saved before
     * the retirement are ignored, so the automated senders fall back to their built-in CS mail.
     * Platform (admin) templates are unaffected.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('notOwnerAuthored', function (Builder $q) {
            $q->whereNotIn('owner_user_id', User::withTrashed()->select('id')->where('role', USER_ROLE_OWNER));
        });
    }
}
