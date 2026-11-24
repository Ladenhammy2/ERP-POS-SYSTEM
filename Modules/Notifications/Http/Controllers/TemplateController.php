<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Support\ContextFactory;
use Modules\Notifications\Support\MessageSanitizer;
use Modules\Notifications\Support\NtfAudit;

class TemplateController extends Controller
{
    /**
     * All templates for the current company, merged over the trigger
     * catalog so unseeded triggers still render a row.
     */
    public function index(): JsonResponse
    {
        $companyId = BranchScope::companyId();

        $existing = NtfTemplate::query()->get()->keyBy('template_for');

        $templates = collect(ContextFactory::TRIGGERS)->map(function ($meta, $key) use ($existing) {
            $tpl = $existing->get($key);

            return [
                'id' => $tpl?->id,
                'template_for' => $key,
                'label' => $tpl?->label ?? $meta['label'],
                'audience' => $tpl?->audience ?? $meta['audience'],
                'email_subject' => $tpl?->email_subject,
                'email_body' => $tpl?->email_body,
                'sms_body' => $tpl?->sms_body,
                'whatsapp_body' => $tpl?->whatsapp_body,
                'in_app_title' => $tpl?->in_app_title,
                'in_app_body' => $tpl?->in_app_body,
                'auto_send_email' => (bool) ($tpl?->auto_send_email),
                'auto_send_sms' => (bool) ($tpl?->auto_send_sms),
                'auto_send_whatsapp' => (bool) ($tpl?->auto_send_whatsapp),
                'auto_send_in_app' => (bool) ($tpl?->auto_send_in_app),
                'auto_send_push' => (bool) ($tpl?->auto_send_push),
                'is_active' => $tpl ? (bool) $tpl->is_active : true,
                'available_tags' => ContextFactory::availableTags($key),
            ];
        })->values();

        return response()->json(['data' => $templates]);
    }

    /**
     * Upsert a template by trigger key — one template per company+trigger.
     */
    public function update(Request $request, string $trigger): JsonResponse
    {
        // Templates drive every customer-facing message company-wide —
        // restricted holders read but never rewrite them.
        BranchScope::assertCanViewCompanyLevel();

        abort_unless(array_key_exists($trigger, ContextFactory::TRIGGERS), 404);

        $validated = $request->validate([
            'email_subject' => 'nullable|string|max:255',
            'email_body' => 'nullable|string|max:65535',
            'sms_body' => 'nullable|string|max:65535',
            'whatsapp_body' => 'nullable|string|max:65535',
            'in_app_title' => 'nullable|string|max:255',
            'in_app_body' => 'nullable|string|max:65535',
            'auto_send_email' => 'nullable|boolean',
            'auto_send_sms' => 'nullable|boolean',
            'auto_send_whatsapp' => 'nullable|boolean',
            'auto_send_in_app' => 'nullable|boolean',
            'auto_send_push' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $meta = ContextFactory::TRIGGERS[$trigger];

        // Email bodies are rendered as HTML — scrub them so a template edit
        // can never plant script/on* attributes (stored XSS in the log viewer).
        if (array_key_exists('email_body', $validated)) {
            $validated['email_body'] = MessageSanitizer::clean($validated['email_body']);
        }

        $existing = NtfTemplate::forTrigger(BranchScope::companyId(), $trigger);
        $keys = array_keys($validated);
        $old = $existing ? \Illuminate\Support\Arr::only($existing->getAttributes(), $keys) : null;

        $template = NtfTemplate::withoutGlobalScopes()->updateOrCreate(
            [
                'company_id' => BranchScope::companyId(),
                'template_for' => $trigger,
            ],
            array_merge($validated, [
                'label' => $meta['label'],
                'audience' => $meta['audience'],
            ])
        );

        // Template edits are security-relevant — they change what every
        // future customer sees, and disabling a trigger silences alerts.
        NtfAudit::log(
            $existing ? 'template_updated' : 'template_created',
            'NtfTemplate',
            $template->id,
            $trigger,
            "Notification template '{$trigger}' " . ($existing ? 'updated' : 'created')
                . ($existing && array_key_exists('is_active', $validated) && $existing->is_active != $template->is_active
                    ? ($template->is_active ? ' — ACTIVATED' : ' — DEACTIVATED') : ''),
            $old,
            \Illuminate\Support\Arr::only($template->getAttributes(), $keys)
        );

        return response()->json(['data' => $template, 'message' => __('Template saved.')]);
    }
}
