<?php

declare(strict_types=1);

namespace App\Support;

/**
 * HOW A REFUND IS PAID OUT (2026-12-02, Anthony: "when refunding allow user to select how the refund will occur and
 * give the payment type options related to that agency").
 *
 * The options for one refund:
 *   original      - back to the card / bank account it was paid with, automatically, ONLY when the payment went
 *                   through the agency's Stripe or Helcim and that processor is still connected;
 *   interac, cheque, cash, bank_transfer - the ways this agency takes money (Billing setup > accepted payment
 *                   methods), paid out by the centre; the refund is recorded and the family is told how it is coming.
 * Stored in payment_refunds.refund_method ('stripe' / 'helcim' when it went back automatically).
 */
final class RefundVia
{
    public const LABELS = [
        'interac' => 'Interac e-Transfer',
        'cheque' => 'Cheque',
        'cash' => 'Cash',
        'bank_transfer' => 'Bank transfer',
        'other' => 'Another way (recorded only)',
    ];

    /** "by Interac e-Transfer", "in cash"; null when there is nothing to say. */
    public static function words(?string $via): ?string
    {
        return match ((string) $via) {
            'interac' => 'by Interac e-Transfer',
            'cheque' => 'by cheque',
            'cash' => 'in cash',
            'bank_transfer' => 'by bank transfer',
            default => null,
        };
    }

    /** "Interac e-Transfer" for a stored refund_method, or null. */
    public static function label(?string $via): ?string
    {
        return in_array((string) $via, ['interac', 'cheque', 'cash', 'bank_transfer'], true) ? self::LABELS[$via] : null;
    }

    /** The Refunds screen's reason codes in words. */
    public static function reasonLabel(?string $code): string
    {
        return [
            'requested_by_customer' => 'Family requested it', 'duplicate' => 'Duplicate charge', 'overpayment' => 'Overpayment',
            'goodwill' => 'Goodwill', 'vacation_credit' => 'Vacation credit',
        ][(string) $code] ?? ucfirst(str_replace('_', ' ', (string) $code));
    }

    /** How a stored refund went back, in words: "Back to the card (Stripe)", "Interac e-Transfer", "Recorded". */
    public static function describe(?string $method): string
    {
        return match ((string) $method) {
            'stripe' => 'Back to the card (Stripe)',
            'helcim' => 'Back to the card (Helcim)',
            'manual', '' => 'Recorded',
            default => self::LABELS[(string) $method] ?? ucfirst(str_replace('_', ' ', (string) $method)),
        };
    }

    /** Can this payment go back automatically, and through what? null = no. */
    public static function original(?object $payment): ?string
    {
        if (! $payment) return null;
        $agencyId = ParentBilling::agencyOfFamily((int) $payment->family_id);
        if (! $agencyId) return null;
        try {
            if ((string) $payment->method === 'helcim_card' && ! empty($payment->reference_number) && Helcim::configured($agencyId)) return 'helcim';
            if (str_starts_with((string) $payment->stripe_payment_id, 'pi_') && AgencyStripe::client(AgencyStripe::agencyForFamily((int) $payment->family_id))) return 'stripe';
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /** @return list<array{value:string,label:string}> */
    public static function options(?int $agencyId, ?object $payment): array
    {
        $out = [];
        if (self::original($payment)) {
            $bank = in_array((string) $payment->method, ['stripe_ach', 'eft', 'pad'], true);
            $out[] = ['value' => 'original', 'label' => $bank ? 'Back to the bank account it was paid from (automatic)' : 'Back to the card it was paid with (automatic)'];
        }
        $accepted = (array) (ParentBilling::setup($agencyId)['accepted_payment_methods'] ?? ['stripe_card', 'interac', 'cash', 'cheque']);
        foreach (['interac' => 'interac', 'cheque' => 'cheque', 'cash' => 'cash', 'stripe_ach' => 'bank_transfer'] as $acc => $via) {
            if (in_array($acc, $accepted, true)) $out[] = ['value' => $via, 'label' => self::LABELS[$via]];
        }
        if (! $out) $out[] = ['value' => 'other', 'label' => self::LABELS['other']];
        return $out;
    }

    public static function allowed(?int $agencyId, ?object $payment, string $via): bool
    {
        return in_array($via, array_column(self::options($agencyId, $payment), 'value'), true);
    }
}
