<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderDocument extends Model
{
    protected $fillable = [
        'rider_id', 'document_type', 'document_number', 'issued_on', 'expires_on',
        'issuing_authority', 'document_reference', 'file_path', 'original_filename', 'mime_type', 'file_size', 'status', 'reviewed_by',
        'reviewed_at', 'review_note',
    ];

    protected function casts(): array
    {
        return ['issued_on' => 'date', 'expires_on' => 'date', 'reviewed_at' => 'datetime', 'file_size' => 'integer'];
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_id');
    }
}
