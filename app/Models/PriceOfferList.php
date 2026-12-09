<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PriceOfferList extends Model
{
    use HasFactory;
    use \App\Models\Concerns\Auditable;

    protected string $auditModule = \App\Models\AuditLog::MODULE_PRODUCTS;

    protected $fillable = [
        'user_id',
        'name_ar',
        'name_en',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PriceOfferListItem::class);
    }
}