<?php

namespace Modules\Notifications\Support;

/**
 * Replaces {tag} placeholders in a template with values from a normalized
 * context array built by ContextFactory.
 */
class TagParser
{
    /**
     * Tags whose values are deliberately HTML — produced by helpers that
     * already escape their cell contents. Everything else is escaped when
     * rendering for an HTML (email) body, otherwise a customer named
     * "John <img onerror=…>" becomes stored XSS in the delivery log viewer.
     */
    public const RAW_HTML_TAGS = ['{items_table}', '{products_table}', '{batches_table}'];

    /**
     * @param string $template Template text containing {tag} placeholders.
     * @param array  $context  Normalized context — see ContextFactory::build().
     * @param bool   $forHtml  Escape tag values for HTML output (email bodies).
     */
    public static function parse(?string $template, array $context, bool $forHtml = false): string
    {
        if ($template === null || $template === '') {
            return '';
        }

        $map = static::tagMap($context);

        if ($forHtml) {
            $map = collect($map)
                ->map(fn ($v, $k) => in_array($k, self::RAW_HTML_TAGS, true) ? $v : e((string) $v))
                ->all();
        }

        return str_replace(array_keys($map), array_values($map), $template);
    }

    /**
     * The full {tag} → value map for a context.
     */
    public static function tagMap(array $context): array
    {
        $business = $context['business'] ?? [];
        $branch = $context['branch'] ?? [];
        $contact = $context['contact'] ?? [];
        $doc = $context['doc'] ?? [];
        $payment = $context['payment'] ?? [];
        $extra = $context['extra'] ?? [];

        $precision = (int) ($business['precision'] ?? 2);

        $map = [
            '{business_name}' => $business['name'] ?? '',
            '{business_email}' => $business['email'] ?? '',
            '{business_phone}' => $business['phone'] ?? '',
            '{branch_name}' => $branch['name'] ?? '',
            '{contact_name}' => $contact['name'] ?? '',
            '{contact_email}' => $contact['email'] ?? '',
            '{contact_mobile}' => $contact['phone'] ?? '',
            '{doc_number}' => $doc['number'] ?? '',
            '{doc_date}' => $doc['date'] ?? '',
            '{invoice_no}' => $doc['number'] ?? '',
            '{po_number}' => $doc['number'] ?? '',
            '{quote_number}' => $doc['number'] ?? '',
            '{proforma_number}' => $doc['number'] ?? '',
            '{return_number}' => $doc['number'] ?? '',
            '{total_amount}' => self::money($doc['total'] ?? null, $precision),
            '{paid_amount}' => self::money($doc['paid'] ?? null, $precision),
            '{due_amount}' => self::money($doc['due'] ?? null, $precision),
            '{payment_status}' => ucfirst(strtolower((string) ($doc['payment_status'] ?? ''))),
            '{payment_no}' => $payment['number'] ?? '',
            '{payment_amount}' => self::money($payment['amount'] ?? null, $precision),
            '{payment_method}' => $payment['method'] ?? '',
            '{collected_by}' => $payment['collected_by'] ?? '',
            '{items_table}' => self::itemsTable($context['items'] ?? [], $precision),
            '{items_list}' => self::itemsList($context['items'] ?? [], $precision),
            '{date}' => now()->toDateString(),
        ];

        // Extra context keys become {key} tags — scalars only; structured
        // extras (body_overrides, items, …) are consumed elsewhere.
        foreach ($extra as $key => $value) {
            if (is_scalar($value)) {
                $map['{'.$key.'}'] = (string) $value;
            }
        }

        return $map;
    }

    private static function money($amount, int $precision = 2): string
    {
        return $amount === null ? '' : number_format((float) $amount, $precision);
    }

    /** HTML table of line items — for email bodies. */
    private static function itemsTable(array $items, int $precision = 2): string
    {
        if (empty($items)) {
            return '';
        }

        $rows = '';
        foreach ($items as $item) {
            $rows .= '<tr>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;">'.e($item['name'] ?? '').'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;text-align:right;">'.e((string) ($item['qty'] ?? '')).'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;text-align:right;">'.e(self::money($item['total'] ?? null, $precision)).'</td>'
                .'</tr>';
        }

        return '<table style="border-collapse:collapse;width:100%;">'
            .'<tr><th style="padding:4px 8px;border:1px solid #ddd;text-align:left;">Item</th>'
            .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:right;">Qty</th>'
            .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:right;">Total</th></tr>'
            .$rows.'</table>';
    }

    /** Plain-text item lines — for SMS/WhatsApp bodies. */
    private static function itemsList(array $items, int $precision = 2): string
    {
        return collect($items)
            ->map(fn ($i) => ($i['name'] ?? '').' x'.($i['qty'] ?? '').' = '.self::money($i['total'] ?? null, $precision))
            ->implode("\n");
    }
}
