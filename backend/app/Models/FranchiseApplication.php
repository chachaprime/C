<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FranchiseApplication extends Model
{
    protected $fillable = ['user_id', 'business_id', 'proposed_name', 'legal_name', 'registration_number', 'country_id', 'city_id', 'contact_name', 'email', 'phone', 'address', 'business_plan', 'status', 'review_note', 'reviewed_by', 'reviewed_at'];
    protected function casts(): array { return ['reviewed_at' => 'immutable_datetime']; }
    public function applicant(): BelongsTo { return $this->belongsTo(User::class, 'user_id'); }
    public function business(): BelongsTo { return $this->belongsTo(Business::class); }
    public function country(): BelongsTo { return $this->belongsTo(Country::class); }
    public function city(): BelongsTo { return $this->belongsTo(City::class); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
