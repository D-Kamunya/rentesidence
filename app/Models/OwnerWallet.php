<?php
namespace App\Models;
 
use Illuminate\Database\Eloquent\Model;
 
class OwnerWallet extends Model
{
    protected $fillable = ['user_id', 'balance'];
 
    protected $casts = [
        'balance' => 'float',
    ];
 
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
 
    public function transactions()
    {
        return $this->hasMany(WalletTransaction::class, 'owner_wallet_id');
    }

    public function withdrawals()
    {
        return $this->hasMany(WithdrawalRequest::class, 'owner_wallet_id');
    }
 
    // ── Money totals. One definition for the owner's page and every admin page, so that
    //    balance = earned − withdrawn − in progress always holds. ──

    public function earnedTotal(): float
    {
        return round((float) $this->transactions()->income()->sum('net_amount'), 2);
    }

    /** Actually paid out: not merely requested, and not rejected or failed. */
    public function withdrawnTotal(): float
    {
        return round((float) $this->withdrawals()->where('status', 'approved')->sum('amount'), 2);
    }

    /** Requested and already taken off the balance, but not paid yet. */
    public function inProgressTotal(): float
    {
        return round((float) $this->withdrawals()->whereIn('status', ['pending', 'processing'])->sum('amount'), 2);
    }

    /**
     * Get or create wallet for a given user_id.
     */
    public static function forUser(int $userId): self
    {
        return static::firstOrCreate(
            ['user_id' => $userId],
            ['balance' => 0.00]
        );
    }
}