<?php

namespace App\Modules\Accounting\Support;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentTemplate;
use App\Modules\Shared\Support\SimplePdf;
use App\Modules\Wallet\Support\Money;
use DateTimeInterface;

/**
 * The document a merchant can hand to somebody else.
 *
 * The desk shows a live ledger row; this is the frozen paper version of it — the
 * workspace's own name across the header, the template's greeting and footer
 * wrapped around it, and the lines exactly as they were written rather than as
 * the catalogue would describe them today. It renders through the base-font
 * writer the marketplace receipts already use, so a Books PDF needs no new
 * package, and the paper size comes off the template because a customer in the
 * United States should not be handed an A4.
 */
class DocumentPdf
{
    public static function render(Document $document, ?DocumentTemplate $template = null): string
    {
        $pdf = new SimplePdf;
        $pdf->pageSize($template?->paper_size ?? 'a4');

        $workspace = $document->workspace;
        $party = $document->party;

        $pdf->line((string) ($workspace?->name ?? config('app.name', 'Atutu')), 20, true, 2);

        $meta = collect([
            $workspace?->address,
            $workspace?->phone,
            $workspace?->email,
        ])->filter(static fn ($value): bool => trim((string) $value) !== '')->implode(' · ');

        if ($meta !== '') {
            $pdf->line($meta, 9, false, 14);
        }

        $pdf->line(mb_strtoupper($document->kindLabel()), 12, true, 2);
        $pdf->line($document->number, 18, true, 4);

        if ($document->reference !== null && $document->reference !== '') {
            $pdf->line('Reference: '.$document->reference, 10, false, 3);
        }

        $pdf->line('Issued: '.self::date($document->issue_date), 10, false, 3);

        if ($document->due_date !== null) {
            $pdf->line('Due: '.self::date($document->due_date), 10, false, 3);
        }

        $pdf->line('Status: '.$document->statusLabel(), 10, false, 12);

        if ($party !== null) {
            $pdf->line($document->direction === Document::DIRECTION_OUT ? 'Vendor' : 'Billed to', 10, true, 3);
            $pdf->line((string) $party->name, 12, false, 2);

            foreach ([$party->email, $party->phone, $party->address] as $detail) {
                if (trim((string) $detail) !== '') {
                    $pdf->line((string) $detail, 10, false, 2);
                }
            }
        }

        if ($template !== null && trim((string) $template->greeting) !== '') {
            $pdf->space(10);
            $pdf->line($template->greeting, 11, false, 2);
        }

        $pdf->space(12);

        foreach ($document->items as $line) {
            $label = trim((string) $line->description);

            if ($label === '') {
                $label = (string) ($line->catalogItem?->name ?: 'Item');
            }

            $quantity = (float) $line->quantity;
            $detail = [];

            if (abs($quantity - 1.0) > 0.0005) {
                $detail[] = self::number($quantity).' '.(string) ($line->unit ?? '').' @ '.self::money($document, (int) $line->unit_price);
            }

            if ((int) $line->tax_amount > 0) {
                $detail[] = 'incl. '.self::money($document, (int) $line->tax_amount).' tax';
            }

            $pdf->line($label.($detail === [] ? '' : '  ('.implode(', ', $detail).')'), 11, false, 2);
            $pdf->line(self::money($document, (int) $line->line_total), 11, true, 6, 'right');
        }

        $pdf->space(10);
        $pdf->line('Subtotal  '.self::money($document, (int) $document->subtotal), 10, false, 3, 'right');

        if ((int) $document->discount > 0) {
            $pdf->line('Discount  -'.self::money($document, (int) $document->discount), 10, false, 3, 'right');
        }

        if ((int) $document->tax_total > 0) {
            $pdf->line('Tax  '.self::money($document, (int) $document->tax_total), 10, false, 3, 'right');
        }

        $pdf->line($document->isReversal() ? 'Credit  -'.self::money($document, (int) $document->grand_total) : 'Total  '.self::money($document, (int) $document->grand_total), 13, true, 6, 'right');

        if ((int) $document->amount_paid > 0) {
            $pdf->line('Paid  -'.self::money($document, (int) $document->amount_paid), 10, false, 3, 'right');
        }

        if ((int) $document->balance > 0) {
            $pdf->line('Balance due  '.self::money($document, (int) $document->balance), 12, true, 3, 'right');
        }

        $notes = trim((string) $document->notes);

        if ($notes !== '') {
            $pdf->space(10);
            $pdf->line('Notes', 10, true, 3);
            $pdf->line($notes, 10, false, 3);
        }

        if ($template !== null && trim((string) $template->terms) !== '') {
            $pdf->space(6);
            $pdf->line('Terms', 10, true, 3);
            $pdf->line($template->terms, 10, false, 3);
        }

        $footer = trim((string) ($template?->footer ?? ''));

        $pdf->space(12);
        $pdf->line(
            $footer !== ''
                ? $footer
                : 'Generated by '.(string) config('app.name', 'Atutu').' on '.now()->format('Y-m-d H:i').'.',
            9,
            false,
            3,
        );

        return SimplePdf::render($pdf);
    }

    private static function money(Document $document, int $amount): string
    {
        return Money::format($amount, $document->currency ?: Money::priceCode());
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }

    private static function date(?DateTimeInterface $date): string
    {
        return $date === null ? '' : $date->format('Y-m-d');
    }
}
