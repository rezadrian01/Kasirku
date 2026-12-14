<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Order extends Model
{
    /** @use HasFactory<\Database\Factories\OrderFactory> */
    use HasFactory;

    public const STATUSES = ['pending', 'completed', 'cancelled'];

    protected $fillable = ['customer_name', 'table_number', 'status'];

    protected static function booted(): void
    {
        // public_id is the unguessable identifier customers use to view their
        // order; the numeric id stays internal to the admin area.
        static::creating(function (Order $order) {
            $order->public_id ??= (string) Str::uuid();
        });
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItems::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    public function getTotalPriceAttribute()
    {
        return $this->orderItems->sum(function ($item) {
            return $item->subtotal;
        });
    }
}
