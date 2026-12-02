<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A named, tokenized guided-demo link issued by an admin to a specific prospect, so we can see
 * whether (and how far) they went through it. Affiliate links track via their lead instead.
 */
class DemoInvite extends Model
{
    protected $fillable = ['token', 'name', 'email', 'phone', 'note', 'created_by'];

    protected $casts = [
        'opened_at'      => 'datetime',
        'last_opened_at' => 'datetime',
        'completed_at'   => 'datetime',
    ];

    public static function issue(array $data, int $adminId): self
    {
        return static::create($data + ['token' => Str::random(40), 'created_by' => $adminId]);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function url(): string
    {
        return route('demo.invite', $this->token);
    }

    public function status(): string
    {
        return $this->completed_at ? 'watched' : ($this->opened_at ? 'opened' : 'sent');
    }
}
