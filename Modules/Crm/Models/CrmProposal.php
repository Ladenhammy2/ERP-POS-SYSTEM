<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Proforma;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CrmProposal extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_proposals';

    protected $fillable = [
        'company_id', 'branch_id', 'contact_id', 'template_id', 'proforma_id',
        'subject', 'body', 'attachments', 'status', 'sent_at', 'created_by',
        'client_request_id',
    ];

    protected $casts = [
        'attachments' => 'array',
        'sent_at' => 'datetime',
    ];

    public function contact()
    {
        return $this->belongsTo(CrmContact::class, 'contact_id');
    }

    public function template()
    {
        return $this->belongsTo(CrmProposalTemplate::class, 'template_id');
    }

    public function proforma()
    {
        return $this->belongsTo(Proforma::class, 'proforma_id');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
