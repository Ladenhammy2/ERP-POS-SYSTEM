<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CrmProposalTemplate extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_proposal_templates';

    protected $fillable = [
        'company_id', 'subject', 'body', 'attachments', 'created_by',
    ];

    protected $casts = [
        'attachments' => 'array',
    ];

    public function proposals()
    {
        return $this->hasMany(CrmProposal::class, 'template_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
