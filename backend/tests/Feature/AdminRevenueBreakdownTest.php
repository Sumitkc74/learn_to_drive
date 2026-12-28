<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Revenue breakdown presentation: platform revenue is grouped apart
 * from booking gross/payout and simulated money (so the table never
 * reads as one list to add up), shares are shown against the total,
 * paisa decimals are not rounded away, and a failed revenue query
 * shows "Unavailable" instead of a false Rs 0.
 */
class AdminRevenueBreakdownTest extends TestCase
{
    private function render(array $revenue): string
    {
        return view('admin.dashboard-components.revenue', ['revenue' => $revenue])->render();
    }

    private function revenue(array $overrides = []): array
    {
        return $overrides + [
            'total_paisa' => 95000,
            'premium_manual_paisa' => 50000,
            'premium_esewa_paisa' => 0,
            'premium_khalti_paisa' => 0,
            'bookings_paisa' => 250000,
            'session_bookings_paisa' => 100000,
            'private_sessions_paisa' => 150000,
            'class_packages_paisa' => 0,
            'commission_paisa' => 25000,
            'school_payout_paisa' => 225000,
            'enrollment_fees_paisa' => 20000,
            'simulated_paisa' => 850000,
        ];
    }

    public function test_breakdown_groups_platform_booking_and_simulated_money_with_shares(): void
    {
        $html = $this->render($this->revenue());

        // Heading is a real heading under the dashboard "Money" h2.
        $this->assertStringContainsString('<h3 class="ltd-panel__title mb-1">Revenue breakdown</h3>', $html);
        // Groups make clear what is added and what is not.
        $this->assertStringContainsString('Counts toward platform revenue', $html);
        $this->assertStringContainsString('Booking money — already split above, not added again', $html);
        $this->assertStringContainsString('Premium + booking commission + enrollment fees + class/packages', $html);
        // Summary tiles + share of total (500 of 950 = 52.6%).
        $this->assertStringContainsString('52.6% of total', $html);
        $this->assertStringContainsString('aria-label="Premium — manual share of total platform revenue"', $html);
        $this->assertStringContainsString('Rs 950', $html);
        $this->assertStringContainsString('Rs 2,250', $html);
        $this->assertStringContainsString('Simulated/practice payments (not revenue)', $html);
        // Drill-down links to the payment lists.
        $this->assertStringContainsString(route('admin.premium-payments.index'), $html);
        $this->assertStringContainsString(route('admin.school-payments'), $html);
    }

    public function test_summary_tiles_add_up_to_total_including_class_packages(): void
    {
        // Total includes class/packages (DashboardController), so the
        // KPI tiles must too or they visibly mismatch the total.
        $html = $this->render($this->revenue([
            'total_paisa' => 125000,
            'class_packages_paisa' => 30000,
        ]));

        $this->assertStringContainsString('Class/packages', $html);
        // 500 + 250 + 200 + 300 = 1,250 total.
        $this->assertStringContainsString('Rs 1,250', $html);
        $this->assertStringContainsString('Rs 300', $html);
        $this->assertStringContainsString('(24% of total)', $html);
    }

    public function test_breakdown_keeps_paisa_decimals_and_says_when_revenue_is_zero(): void
    {
        $html = $this->render($this->revenue([
            'total_paisa' => 50050,
            'premium_manual_paisa' => 50050,
            'commission_paisa' => 0,
            'enrollment_fees_paisa' => 0,
        ]));
        $this->assertStringContainsString('Rs 500.50', $html);

        $zero = $this->render(array_map(fn () => 0, $this->revenue()));
        $this->assertStringContainsString('No real revenue yet.', $zero);
        $this->assertStringNotContainsString('progressbar', $zero);
    }

    public function test_breakdown_unavailable_never_shows_false_zero(): void
    {
        $html = $this->render(array_map(fn () => null, $this->revenue()));

        $this->assertStringContainsString('Unavailable', $html);
        $this->assertStringNotContainsString('Rs 0', $html);
    }
}
