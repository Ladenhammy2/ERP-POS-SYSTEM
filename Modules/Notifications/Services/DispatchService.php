<?php

namespace Modules\Notifications\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Modules\Notifications\Jobs\SendNotificationJob;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfPushToken;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Support\ContextFactory;
use Modules\Notifications\Support\ErrorScrubber;
use Modules\Notifications\Support\MessageSanitizer;
use Modules\Notifications\Support\TagParser;

/**
 * Notification dispatch engine — the class behind the
 * 'notifications.dispatcher' container binding that core code reaches
 * through App\Support\NotificationDispatcher.
 *
 * trigger()   — automatic path: template channel toggles decide what sends.
 * sendManual()— manual path: caller picks channels + recipients + body.
 * deliver()   — executes a single queued log row (called by SendNotificationJob).
 */
class DispatchService
{
    public const CHANNELS = ['email', 'sms', 'whatsapp', 'in_app', 'push'];

    /**
     * Triggers whose in-app deliveries are security alerts — marked
     * non-deletable in the bell UI, and their delivery failures escalate.
     */
    public const SECURITY_TRIGGERS = ['security_alert', 'completed_sale_edited'];

    /**
     * Automatic dispatch — fired from core trigger call sites.
     * Never throws: a notification failure must not break the transaction
     * that raised it.
     */
    public function trigger(string $key, $model = null, array $extra = []): ?array
    {
        try {
            if (! $model instanceof Model || empty($model->company_id)) {
                return null;
            }

            $companyId = (int) $model->company_id;
            $template = NtfTemplate::forTrigger($companyId, $key);

            if (! $template || ! $template->is_active) {
                return null;
            }

            $context = ContextFactory::build($key, $model, $extra);

            $channels = array_filter([
                'email' => $template->auto_send_email,
                'sms' => $template->auto_send_sms,
                'whatsapp' => $template->auto_send_whatsapp,
                'in_app' => $template->auto_send_in_app,
                'push' => $template->auto_send_push,
            ]);

            return $this->enqueue($template, $context, array_keys($channels), $model);
        } catch (\Throwable $e) {
            Log::warning('Notifications: trigger failed', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Scheduled/internal dispatch — no source document (low-stock, daily
     * summary). Called by the module's console commands.
     */
    public function triggerSystem(string $key, int $companyId, array $extra = []): array
    {
        try {
            $template = NtfTemplate::forTrigger($companyId, $key);

            if (! $template || ! $template->is_active) {
                return [];
            }

            $context = ContextFactory::buildSystem($key, $companyId, $extra);

            $channels = array_keys(array_filter([
                'email' => $template->auto_send_email,
                'sms' => $template->auto_send_sms,
                'whatsapp' => $template->auto_send_whatsapp,
                'in_app' => $template->auto_send_in_app,
                'push' => $template->auto_send_push,
            ]));

            return $this->enqueue($template, $context, $channels, null);
        } catch (\Throwable $e) {
            Log::warning('Notifications: system trigger failed', [
                'key' => $key, 'company' => $companyId, 'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Manual send — the "Send Notification" modal / test endpoint path.
     *
     * @param array $channels   e.g. ['email', 'in_app']
     * @param array $overrides  optional ['email' => ..., 'phone' => ..., 'user_ids' => [...], 'subject' => ..., 'bodies' => ['channel' => 'text']]
     */
    public function sendManual(string $key, Model $model, array $channels, array $overrides = []): array
    {
        $companyId = (int) $model->company_id;
        $template = NtfTemplate::forTrigger($companyId, $key)
            ?: new NtfTemplate(['template_for' => $key, 'company_id' => $companyId, 'audience' => ContextFactory::TRIGGERS[$key]['audience'] ?? 'customer']);

        $context = ContextFactory::build($key, $model);
        $context['extra']['manual_send'] = true;
        $context['recipient'] = array_merge($context['recipient'], array_filter([
            'email' => $overrides['email'] ?? null,
            'phone' => $overrides['phone'] ?? null,
        ]));
        if (! empty($overrides['user_ids'])) {
            $context['recipient']['user_ids'] = $overrides['user_ids'];
        }
        if (! empty($overrides['subject'])) {
            $context['extra']['subject_override'] = $overrides['subject'];
        }
        if (! empty($overrides['bodies'])) {
            $context['extra']['body_overrides'] = $overrides['bodies'];
        }

        return $this->enqueue($template, $context, $channels, $model) ?? [];
    }

    /**
     * Parsed preview for the modal/test screens.
     */
    public function preview(string $key, Model $model): array
    {
        $companyId = (int) $model->company_id;
        $template = NtfTemplate::forTrigger($companyId, $key);
        $context = ContextFactory::build($key, $model);

        $bodies = [];
        foreach (self::CHANNELS as $channel) {
            [$bodyField, $subjectField] = self::fieldsFor($channel);
            $bodies[$channel] = [
                'subject' => TagParser::parse($template?->{$subjectField}, $context),
                'body' => TagParser::parse($template?->{$bodyField}, $context, $channel === 'email'),
            ];
        }

        return [
            'template' => $template,
            'context_tags' => TagParser::tagMap($context),
            'bodies' => $bodies,
            'recipient' => $context['recipient'],
        ];
    }

    /**
     * Execute one queued log row — invoked by SendNotificationJob (and
     * directly by testEmail). NTF-04: the queued → sending transition is
     * an ATOMIC conditional update — a resend racing the original job,
     * or two resends, can only ever let one claimant through, so the
     * same customer message can't deliver twice.
     */
    public function deliver(NtfLog $log): void
    {
        if ($log->status !== 'queued') {
            // sent/failed are terminal; 'sending' means another process
            // already holds the claim — never redeliver on a stale copy.
            return;
        }

        $claimed = NtfLog::withoutGlobalScopes()
            ->whereKey($log->id)
            ->where('status', 'queued')
            ->update(['status' => 'sending']) > 0;

        if (! $claimed) {
            return;
        }
        $log->status = 'sending';

        $settings = NtfSetting::forCompany((int) $log->company_id);

        $sender = match ($log->channel) {
            'email' => new Channels\EmailChannel(),
            'sms' => new Channels\SmsChannel(),
            'whatsapp' => new Channels\WhatsAppChannel(),
            'in_app' => new Channels\InAppChannel(),
            'push' => new Channels\PushChannel(),
            default => null,
        };

        if (! $sender) {
            $log->update(['status' => 'failed', 'error_message' => "Unknown channel {$log->channel}"]);

            return;
        }

        try {
            $sender->send($log, $settings);
            $log->update(['status' => 'sent', 'error_message' => null]);
        } catch (\Throwable $e) {
            $log->update(['status' => 'failed', 'error_message' => self::scrubError($e->getMessage())]);

            // A security alert that can't reach anyone is itself a security
            // event — the audit row lets the alert observer re-signal it
            // over a different channel.
            if (in_array($log->template_for, self::SECURITY_TRIGGERS, true)) {
                $this->auditDeliveryFailure($log);
            }
        }
    }

    /** Gateway error bodies can echo request params — never store secrets. */
    private static function scrubError(string $message): string
    {
        return ErrorScrubber::clean($message);
    }

    private function auditDeliveryFailure(NtfLog $log): void
    {
        try {
            \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->create([
                'company_id' => $log->company_id,
                'branch_id' => $log->branch_id,
                'user_id' => $log->created_by ?? \App\Models\User::withoutGlobalScopes()
                    ->where('role', 'admin')
                    ->whereHas('companies', fn ($q) => $q->where('companies.id', $log->company_id))
                    ->value('id'),
                'module' => 'notifications',
                'action' => 'security_delivery_failed',
                'subject_type' => 'NtfLog',
                'subject_id' => $log->id,
                'subject_name' => $log->template_for,
                'description' => "Security notification #{$log->id} ({$log->template_for}) failed to deliver via {$log->channel}: " . self::scrubError((string) $log->error_message),
                'new_values' => [
                    'channel' => $log->channel,
                    'recipient' => $log->recipient_address,
                ],
            ]);
        } catch (\Throwable $ignored) {
        }
    }

    // ─── Internals ───────────────────────────────────────────────────

    /**
     * Create a queued log row per channel×recipient and dispatch a job for each.
     */
    private function enqueue(NtfTemplate $template, array $context, array $channels, ?Model $model): array
    {
        $companyId = (int) $template->company_id;
        $settings = NtfSetting::forCompany($companyId);
        $logs = [];

        foreach ($channels as $channel) {
            $recipients = $this->recipientsFor($channel, $context, $settings, $template->audience ?? 'customer');
            if (empty($recipients)) {
                continue; // no address/users for this channel — nothing to log
            }

            [$bodyField, $subjectField] = self::fieldsFor($channel);
            $overrides = $context['extra']['body_overrides'] ?? [];

            if ($channel === 'email' && ! empty($context['extra']['email_html'])) {
                // Server-rendered report HTML (daily summary etc.) — already
                // built and escaped upstream, so it bypasses tag parsing and
                // the user-content sanitizer.
                $body = (string) $context['extra']['email_html'];
            } elseif (array_key_exists($channel, $overrides)) {
                $override = (string) $overrides[$channel];
                // Email bodies are HTML — user-authored markup goes through
                // the sanitizer before tags are substituted (stored-XSS bar).
                if ($channel === 'email') {
                    $override = MessageSanitizer::clean($override);
                }
                $body = TagParser::parse($override, $context, $channel === 'email');
            } else {
                $body = TagParser::parse($template->{$bodyField}, $context, $channel === 'email');
            }

            if (trim($body) === '') {
                continue;
            }

            $subject = $context['extra']['subject_override']
                ?? TagParser::parse($template->{$subjectField}, $context);

            foreach ($recipients as $address => $name) {
                $payload = isset($context['items']) ? [
                    'items' => $context['items'],
                    'product_count' => $context['product_count'] ?? null,
                ] : [];

                // Statement logs carry their ledger period so DocumentPdf
                // can re-render the same month at delivery time.
                foreach (['statement_from', 'statement_to', 'statement_period'] as $pk) {
                    if (isset($context['extra'][$pk])) {
                        $payload[$pk] = $context['extra'][$pk];
                    }
                }

                // Email chart spec (daily summary) — persisted per log so a
                // resend reproduces the identical graph.
                if ($channel === 'email' && isset($context['extra']['chart'])) {
                    $payload['chart'] = $context['extra']['chart'];
                }

                // Security-trigger bell rows are flagged non-deletable; manual
                // sends are attributed so staff can tell a real system alert
                // from a user-authored push.
                if (in_array($template->template_for, self::SECURITY_TRIGGERS, true)) {
                    $payload['security'] = true;
                }
                if (! empty($context['extra']['manual_send'])) {
                    $payload['manual'] = true;
                    $payload['sent_by'] = auth()->user()?->name;
                }

                $log = NtfLog::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'branch_id' => $model->branch_id ?? null,
                    'channel' => $channel,
                    'template_for' => $template->template_for,
                    'recipient_address' => $address,
                    'recipient_name' => $name,
                    'subject' => $subject,
                    'message_body' => $body,
                    'payload' => $payload ?: null,
                    'status' => 'queued',
                    'notifiable_type' => $model ? $model->getMorphClass() : null,
                    'notifiable_id' => $model?->getKey(),
                    'created_by' => auth()->id(),
                ]);

                SendNotificationJob::dispatch($log->id);
                $logs[] = $log->id;
            }
        }

        return $logs;
    }

    /**
     * @return array<string, string|null> address => name for one channel
     */
    private function recipientsFor(string $channel, array $context, NtfSetting $settings, string $audience): array
    {
        $recipient = $context['recipient'] ?? [];
        $internal = $audience === 'internal';
        $toCompany = ($context['recipient_mode'] ?? null) === 'company';

        // Consent check: contacts who opted out get nothing on external
        // channels. Manual resend from the delivery log bypasses this —
        // that is staff-initiated service recovery, not a campaign.
        $staffOnly = in_array($channel, ['in_app', 'push'], true);

        if (! $internal && ! $toCompany && ! empty($recipient['opted_out']) && ! $staffOnly) {
            return [];
        }

        // in_app and push always target staff, regardless of audience.
        // Company-directed triggers send external channels to the company's
        // own contact details instead (e.g. daily sales summary).
        if ($staffOnly || ($internal && ! $toCompany)) {
            $users = $this->internalUsers($context, $settings);

            // Push only queues for staff with a registered device — a user
            // without the app installed is not a delivery failure.
            if ($channel === 'push') {
                $withDevice = NtfPushToken::whereIn('user_id', $users->pluck('id'))->distinct()->pluck('user_id')->all();
                $users = $users->whereIn('id', $withDevice);
            }

            return match ($channel) {
                'in_app', 'push' => $users->mapWithKeys(fn (User $u) => [(string) $u->id => $u->name])->all(),
                'email' => $users->filter->email->mapWithKeys(fn (User $u) => [$u->email => $u->name])->all(),
                default => $users->filter->phone->mapWithKeys(fn (User $u) => [$u->phone => $u->name])->all(),
            };
        }

        if ($channel === 'email') {
            return $recipient['email'] ? [$recipient['email'] => $recipient['name']] : [];
        }

        // sms + whatsapp ride on the contact's phone
        return $recipient['phone'] ? [$recipient['phone'] => $recipient['name']] : [];
    }

    /**
     * Internal alert audience — configured user ids, else admins +
     * notifications.manage holders inside the company.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function internalUsers(array $context, NtfSetting $settings)
    {
        $companyId = (int) $settings->company_id;
        $memberOfCompany = fn ($q) => $q->where(function ($m) use ($companyId) {
            $m->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId))
                ->orWhereHas('branches', fn ($b) => $b->where('branches.company_id', $companyId));
        });

        // Manual-send override wins, then module settings, then fallback.
        $manualIds = $context['recipient']['user_ids'] ?? [];
        $ids = $manualIds;
        if (empty($ids)) {
            $ids = $settings->internal_recipient_ids ?? [];
        }

        if (empty($ids)) {
            return User::withoutGlobalScopes()
                ->where($memberOfCompany)
                ->get()
                // Company-wide figures (daily P&L, all-branch stock/expiry)
                // go to unrestricted members only — a branch-restricted
                // user's alert would leak the other branches' totals.
                ->filter(fn (User $u) => $u->accessibleBranchIds($companyId) === null
                    && ($u->isAdmin() || $u->hasPermission('notifications.manage')))
                ->values();
        }

        // Ids were validated when stored — re-check membership at send time
        // so a user later removed from the company stops receiving alerts.
        $users = User::withoutGlobalScopes()
            ->whereIn('id', $ids)
            ->where($memberOfCompany)
            ->get();

        // The stored settings list receives scheduled company-wide alerts
        // (P&L, all-branch stock/expiry) — restricted members must not be
        // on it. Manually-chosen user_ids are a direct message, not a bulk
        // alert, so they stay membership-checked only.
        if (empty($manualIds)) {
            $users = $users
                ->filter(fn (User $u) => $u->accessibleBranchIds($companyId) === null)
                ->values();
        }

        return $users;
    }

    private static function fieldsFor(string $channel): array
    {
        return match ($channel) {
            'email' => ['email_body', 'email_subject'],
            'sms' => ['sms_body', 'email_subject'],
            'whatsapp' => ['whatsapp_body', 'email_subject'],
            'in_app', 'push' => ['in_app_body', 'in_app_title'],
            default => ['email_body', 'email_subject'],
        };
    }
}
