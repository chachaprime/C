<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FranchiseBranchStaff extends Model
{
    protected $fillable = ['branch_id', 'user_id', 'role_code', 'status', 'assigned_by'];
    public function branch(): BelongsTo { return $this->belongsTo(FranchiseBranch::class, 'branch_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function assignedBy(): BelongsTo { return $this->belongsTo(User::class, 'assigned_by'); }
}
