<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FranchiseTerritory extends Model
{
    protected $fillable = ['franchise_business_id', 'country_id', 'city_id', 'territory_name', 'area_description', 'postal_codes', 'status', 'review_note', 'requested_by', 'reviewed_by', 'reviewed_at'];
    protected function casts(): array { return ['postal_codes' => 'array', 'reviewed_at' => 'immutable_datetime']; }
    public function franchise(): BelongsTo { return $this->belongsTo(Business::class, 'franchise_business_id'); }
    public function country(): BelongsTo { return $this->belongsTo(Country::class); }
    public function city(): BelongsTo { return $this->belongsTo(City::class); }
    public function branches(): HasMany { return $this->hasMany(FranchiseBranch::class, 'territory_id'); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requested_by'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
