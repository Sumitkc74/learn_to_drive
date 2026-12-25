<?php

namespace App\Services;

/**
 * Single source of truth for what Premium messaging and actions may be
 * shown, derived only from the actual payments configuration.
 *
 * Rules (Slice A, item 1):
 * - A price is shown only when an amount at or above the minimum the
 *   payment actions accept (Rs 10 = 1000 paisa) AND an access period
 *   (lifetime, or a positive number of days) are configured. A price
 *   without a period, or a period without a price, is not an offer.
 * - Online checkout is offered only for gateways PremiumGateway
 *   reports ready (enabled, priced, credentialed, live-mode rules).
 * - Manual payment is offered only when it is enabled, priced, and at
 *   least one receiving method (eSewa / Khalti / bank) is configured.
 *   The demo/simulated variant exists only inside that same gate, so
 *   "simulate a payment" never appears for an unpriced offer.
 * - Nothing here invents a price, a checkout, or a demo.
 */
class PremiumOffer
{
    public const MIN_AMOUNT_PAISA = 1000;

    public function priceConfigured(): bool
    {
        return (int) config('payments.amount_paisa') >= self::MIN_AMOUNT_PAISA
            && ((bool) config('payments.lifetime') || (int) config('payments.days') > 0);
    }

    public function amountPaisa(): ?int
    {
        return $this->priceConfigured() ? (int) config('payments.amount_paisa') : null;
    }

    public function lifetime(): bool
    {
        return $this->priceConfigured() && (bool) config('payments.lifetime');
    }

    public function days(): ?int
    {
        return $this->priceConfigured() && ! config('payments.lifetime')
            ? (int) config('payments.days')
            : null;
    }

    /** @return list<string> gateway names whose checkout may start now */
    public function gateways(): array
    {
        if (! $this->priceConfigured()) {
            return [];
        }
        $gateway = app(PremiumGateway::class);

        return array_values(array_filter(
            ['khalti', 'esewa'],
            fn (string $name) => $gateway->ready($name)
        ));
    }

    public function checkoutAvailable(): bool
    {
        return $this->gateways() !== [];
    }

    /** @return list<string> manual methods with receiving details configured */
    public function manualMethods(): array
    {
        if (! $this->priceConfigured() || ! config('payments.manual.enabled')) {
            return [];
        }
        $methods = [];
        if (config('payments.manual.esewa_id')) {
            $methods[] = 'esewa';
        }
        if (config('payments.manual.khalti_id')) {
            $methods[] = 'khalti';
        }
        if (config('payments.manual.bank_details')) {
            $methods[] = 'bank';
        }

        return $methods;
    }

    public function manualAvailable(): bool
    {
        return $this->manualMethods() !== [];
    }

    /** Simulated/demo manual payment: only inside the manual gate. */
    public function manualDemo(): bool
    {
        return $this->manualAvailable() && (bool) config('payments.manual.demo');
    }

    /** Real-money manual payment (configured receiving details). */
    public function manualReal(): bool
    {
        return $this->manualAvailable() && ! config('payments.manual.demo');
    }

    /** Any way to act on the offer right now (checkout or manual/demo). */
    public function anyActionAvailable(): bool
    {
        return $this->checkoutAvailable() || $this->manualAvailable();
    }

    /**
     * Public summary for the API / mobile app. Amount and period are
     * null when unconfigured so clients cannot display an invented
     * price; receiving details and credentials are never included.
     */
    public function summary(): array
    {
        return [
            'pricing_configured' => $this->priceConfigured(),
            'amount_paisa' => $this->amountPaisa(),
            'days' => $this->days(),
            'lifetime' => $this->lifetime(),
            'checkout_gateways' => $this->gateways(),
            'manual_available' => $this->manualAvailable(),
            'manual_demo' => $this->manualDemo(),
            'manual_methods' => $this->manualMethods(),
        ];
    }
}
