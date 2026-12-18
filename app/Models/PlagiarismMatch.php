<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlagiarismMatch extends Model
{
    use HasFactory;

    protected $fillable = [
        'scan_id',
        'source_url',
        'source_title',
        'source_domain',
        'matched_text',
        'original_snippet',
        'similarity_score',
        'start_offset',
        'end_offset',
        'word_count',
        'match_type',
        'match_category',
        'is_excluded',
    ];

    protected $casts = [
        'similarity_score' => 'float',
        'start_offset' => 'integer',
        'end_offset' => 'integer',
        'word_count' => 'integer',
        'is_excluded' => 'boolean',
    ];

    public function scan(): BelongsTo
    {
        return $this->belongsTo(PlagiarismScan::class, 'scan_id');
    }

    public function getCategoryLabelAttribute(): string
    {
        return match ($this->match_category) {
            'minor_changes' => 'Minor Changes',
            'paraphrased' => 'Paraphrased',
            default => 'Identical',
        };
    }

    public function getEffectiveWordCountAttribute(): int
    {
        if ($this->word_count > 0) {
            return $this->word_count;
        }
        $snippet = trim((string) $this->original_snippet);
        if ($snippet === '') {
            return 0;
        }
        return count(preg_split('/\s+/u', $snippet, -1, PREG_SPLIT_NO_EMPTY));
    }
}
