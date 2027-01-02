<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FranchiseComplianceDocument extends Model
{
    protected $fillable = ['franchise_business_id', 'branch_id', 'document_type', 'document_title', 'document_number', 'issued_on', 'expires_on', 'file_path', 'original_filename', 'mime_type', 'file_size', 'status', 'review_note', 'uploaded_by', 'reviewed_by', 'reviewed_at'];
    protected function casts(): array { return ['issued_on' => 'date', 'expires_on' => 'date', 'file_size' => 'integer', 'reviewed_at' => 'immutable_datetime']; }
    public function franchise(): BelongsTo { return $this->belongsTo(Business::class, 'franchise_business_id'); }
    public function branch(): BelongsTo { return $this->belongsTo(FranchiseBranch::class); }
    public function uploader(): BelongsTo { return $this->belongsTo(User::class, 'uploaded_by'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
