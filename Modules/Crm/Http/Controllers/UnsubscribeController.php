<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Crm\Models\CrmContact;

/**
 * Public campaign opt-out. The link is a single-purpose bearer token —
 * GET only confirms (email scanners and link prefetchers must never
 * trigger the opt-out), POST performs it.
 */
class UnsubscribeController extends Controller
{
    public function show(string $token)
    {
        $contact = $this->findByToken($token);

        return view('crm::unsubscribe', [
            'token' => $token,
            'found' => (bool) $contact,
            'already' => $contact?->unsubscribed_at !== null,
        ]);
    }

    public function confirm(Request $request, string $token)
    {
        $contact = $this->findByToken($token);

        if ($contact && ! $contact->unsubscribed_at) {
            $contact->update([
                'unsubscribed_at' => now(),
                'marketing_opt_in' => false,
            ]);
        }

        return view('crm::unsubscribe', [
            'token' => $token,
            'found' => (bool) $contact,
            'already' => false,
            'done' => (bool) $contact,
        ]);
    }

    private function findByToken(string $token): ?CrmContact
    {
        if (strlen($token) < 20 || strlen($token) > 64) {
            return null;
        }

        return CrmContact::withoutGlobalScopes()
            ->where('unsubscribe_token', $token)
            ->first();
    }
}
