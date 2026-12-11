<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\LeadCustomFieldFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One question and answer attached to a lead, from the public inquiry API or typed by staff.
 */
class LeadCustomField extends Model
{
    /** @use HasFactory<LeadCustomFieldFactory> */
    use BelongsToTenant, HasFactory;

    public const MAX_PER_LEAD = 20;

    public const QUESTION_MAX_LENGTH = 255;

    public const ANSWER_MAX_LENGTH = 2000;

    protected $fillable = ['tenant_id', 'lead_id', 'question', 'answer', 'sort_order'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
