<?php

namespace Modules\Crm\Jobs;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Modules\Crm\Models\CrmProposal;
use Modules\Crm\Models\CrmSetting;
use Modules\Crm\Support\ProposalAttachment;

class SendProposalEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  array<int, string>  $extraAttachments  normalized paths under crm/proposal-attachments/
     */
    public function __construct(
        public int $proposalId,
        public string $recipient,
        public array $extraAttachments = [],
    ) {}

    public function handle(): void
    {
        $proposal = CrmProposal::withoutGlobalScopes()
            ->with(['contact', 'template', 'proforma.items.product:id,name,sku', 'company'])
            ->findOrFail($this->proposalId);

        $pdf = Pdf::loadView('crm::proposal', [
            'proposal' => $proposal,
            'contact' => $proposal->contact,
            'company' => $proposal->company,
        ])->output();

        $settings = CrmSetting::withoutGlobalScopes()->where('company_id', $proposal->company_id)->first();
        $from = $settings?->email_gateway_config['from_address'] ?? null;
        $fromName = $settings?->email_gateway_config['from_name'] ?? null;

        $paths = array_merge(
            $proposal->template?->attachments ?? [],
            $proposal->attachments ?? [],
            $this->extraAttachments,
        );

        Mail::html($proposal->body, function ($message) use ($proposal, $pdf, $paths, $from, $fromName) {
            $message->to($this->recipient)
                ->subject($proposal->subject)
                ->attachData($pdf, "proposal-{$proposal->id}.pdf", ['mime' => 'application/pdf']);

            foreach ($paths as $path) {
                $diskPath = self::toStoragePath($path);
                // Private disk first, legacy public copy second — and only
                // ever a file under the proposal-attachments prefix.
                $disk = $diskPath ? ProposalAttachment::disk($diskPath) : null;
                if ($diskPath && $disk) {
                    $message->attach(Storage::disk($disk)->path($diskPath), [
                        'as' => basename($diskPath),
                    ]);
                }
            }

            if ($from) {
                $message->from($from, $fromName);
            }
        });
    }

    /**
     * Accepts a stored path ('crm/proposal-attachments/x.pdf') or a legacy
     * public URL ('/storage/crm/proposal-attachments/x.pdf') and returns
     * the normalized disk path — null for anything outside the prefix,
     * so request-supplied strings can never read arbitrary local files.
     */
    public static function toStoragePath(string $value): ?string
    {
        return ProposalAttachment::normalize($value);
    }
}
