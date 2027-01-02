<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FranchiseAgreement extends Model
{
    protected $fillable = ['franchise_business_id', 'version', 'title', 'agreement_text', 'status', 'content_sha256', 'published_at', 'published_by', 'accepted_by', 'accepted_at', 'acceptance_ip', 'acceptance_user_agent'];
    protected function casts(): array { return ['published_at' => 'immutable_datetime', 'accepted_at' => 'immutable_datetime']; }
    public function franchise(): BelongsTo { return $this->belongsTo(Business::class, 'franchise_business_id'); }
    public function publisher(): BelongsTo { return $this->belongsTo(User::class, 'published_by'); }
    public function accepter(): BelongsTo { return $this->belongsTo(User::class, 'accepted_by'); }
}
