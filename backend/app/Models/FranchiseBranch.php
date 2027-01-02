<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FranchiseBranch extends Model
{
    protected $fillable = ['franchise_business_id', 'city_id', 'territory_id', 'warehouse_id', 'manager_id', 'branch_name', 'branch_code', 'address', 'phone', 'status', 'opened_on', 'notes', 'created_by'];
    protected function casts(): array { return ['opened_on' => 'date']; }
    public function franchise(): BelongsTo { return $this->belongsTo(Business::class, 'franchise_business_id'); }
    public function city(): BelongsTo { return $this->belongsTo(City::class); }
    public function territory(): BelongsTo { return $this->belongsTo(FranchiseTerritory::class, 'territory_id'); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function manager(): BelongsTo { return $this->belongsTo(User::class, 'manager_id'); }
    public function staff(): HasMany { return $this->hasMany(FranchiseBranchStaff::class, 'branch_id'); }
    public function royaltyDeclarations(): HasMany { return $this->hasMany(FranchiseRoyaltyDeclaration::class, 'branch_id'); }
}
