<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerLock extends Model
{
    protected $table = 'customer_locks';

    protected $fillable = ['customer_id', 'user_id', 'token', 'module', 'locked_at', 'heartbeat_at'];

    protected $casts = [
        'locked_at' => 'datetime',
        'heartbeat_at' => 'datetime',
    ];

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
