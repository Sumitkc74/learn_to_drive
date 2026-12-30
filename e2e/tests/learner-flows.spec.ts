import { test, expect, type BrowserContext, type Page } from '@playwright/test';

// Learner flows beyond page loads: real sign-up, the timed mock exam,
// and booking a course end to end (book -> confirmed -> cancel).
//
// Safety gates (these create data, so they never run by accident):
// - Sign-up creates a real account: runs only with
//   E2E_ALLOW_SIGNUP=1, against local/staging. The account uses a
//   unique example.test address and is left in place (no delete
//   endpoint is exercised here); use a throwaway database.
// - Mock exam and booking use the isolated demo student (practice
//   bookings only, pruned with the demo account), like student.spec.ts.
// - The last-seat race fires two simultaneous booking POSTs at one
//   lesson: runs only with E2E_ALLOW_BOOKING_RACE=1, against
//   local/staging on PostgreSQL. On SQLite the loser can get a
//   "database is locked" 500 instead of a clean validation response,
//   which is a local-engine artifact, not the race invariant — the
//   authoritative race proof stays PostgresParallelConcurrencyTest
//   (8 forked racers, exactly 1 winner) in the CI backend-postgres
//   job. This spec proves the same invariant through real HTTP
//   sessions/CSRF, which the forked-controller test does not.

async function demoStudent(page: Page) {
  await page.goto('/learn/demo');
  await page.getByRole('button', { name: /Open demo student/ }).click();
  await expect(page).toHaveURL(/\/learn\/account/);
}

test.describe('learner flows', () => {
  test('sign-up creates an account and lands signed in', async ({ page }) => {
    test.skip(process.env.E2E_ALLOW_SIGNUP !== '1',
      'Set E2E_ALLOW_SIGNUP=1 (local/staging only: creates a real account)');
    const stamp = `${Date.now()}-${Math.floor(Math.random() * 1e6)}`;
    await page.goto('/learn/register');
    // Name selectors: the page also carries auth dialogs with the
    // same fields, so scope to the visible page form.
    const form = page.locator('form[action$="/learn/register"]:visible').first();
    await form.locator('input[name="name"]').fill('E2E Learner');
    await form.locator('input[name="phoneNumber"]').fill('98' + String(Date.now()).slice(-8));
    await form.locator('input[name="email"]').fill(`e2e-${stamp}@example.test`);
    await form.locator('input[name="password"]').fill('e2e-password-123');
    await form.locator('input[name="password_confirmation"]').fill('e2e-password-123');
    await form.locator('input[name="terms"]').check();
    await form.locator('input[name="age"]').check();
    await form.getByRole('button', { name: 'Create account' }).click();
    await expect(page).toHaveURL(/\/learn\/account/);
    // Signed in as the new account (the one-time "account is ready"
    // flash can be consumed by an intermediate redirect, so assert
    // the durable state, not the flash).
    await expect(page.locator('body')).toContainText(/E2E Learner|account is ready/i);
  });

  test('mock exam: start, answer every question, graded pass/fail result', async ({ page }) => {
    await demoStudent(page);
    await page.goto('/learn/practice');
    const start = page.getByRole('button', { name: 'Start mock exam' });
    test.skip((await start.count()) === 0,
      'No mock exam form (question bank empty on this instance)');
    await start.click();
    await expect(page).toHaveURL(/\/learn\/practice\/\d+/);
    await expect(page.locator('body')).toContainText(/Time remaining/);
    const radios = await page.locator('input[type="radio"][value="A"]').all();
    expect(radios.length).toBeGreaterThan(0);
    for (const radio of radios) await radio.check();
    await page.getByRole('button', { name: /Check my answers/ }).click();
    await expect(page.locator('body')).toContainText(/correctly/);
    // The mock verdict line (pass mark 60%) is what separates a mock
    // result from a regular practice result.
    await expect(page.locator('body')).toContainText(/Mock result: (Pass|Not yet)/);
  });

  test('booking: book a course, see it confirmed, cancel it', async ({ page }) => {
    await demoStudent(page);
    await page.goto('/learn/driving-lessons');
    const summary = page.locator('summary', { hasText: 'Book this course' }).first();
    test.skip((await summary.count()) === 0,
      'No bookable course on this instance (seed a future lesson first)');
    await summary.click();
    await page.getByRole('button', { name: 'Confirm course booking' }).first().click();
    await expect(page).toHaveURL(/\/learn\/driving-lessons\/bookings/);
    await expect(page.locator('body')).toContainText(/booking confirmed|Driving lesson booked/i);
    // Clean up: cancel the booking just made so the seat is free for
    // the next run (demo accounts are pruned, but the seat is shared).
    const cancelSummary = page.locator('summary', { hasText: 'Cancel booking' }).first();
    if ((await cancelSummary.count()) > 0) {
      await cancelSummary.click();
      await page.getByRole('button', { name: 'Confirm cancellation' }).first().click();
      await expect(page.locator('body')).toContainText(/cancelled/i);
    }
  });

  test('last seat: two simultaneous bookings produce exactly one winner', async ({ browser }) => {
    test.skip(process.env.E2E_ALLOW_BOOKING_RACE !== '1',
      'Set E2E_ALLOW_BOOKING_RACE=1 (local/staging PostgreSQL only)');
    const contexts: BrowserContext[] = [];
    try {
      const racers: { page: Page; action: string; token: string }[] = [];
      for (let i = 0; i < 2; i++) {
        const context = await browser.newContext();
        contexts.push(context);
        const page = await context.newPage();
        await demoStudent(page);
        await page.goto('/learn/driving-lessons');
        // First bookable lesson's booking form (same lesson for both).
        const form = page.locator('form[action*="/book"]:has(button:text("Confirm course booking"))').first();
        test.skip((await form.count()) === 0,
          'No bookable course on this instance (seed a 1-seat future lesson first)');
        const action = await form.getAttribute('action');
        const token = await form.locator('input[name="_token"]').getAttribute('value');
        expect(action).toBeTruthy();
        expect(token).toBeTruthy();
        racers.push({ page, action: action!, token: token! });
      }
      expect(racers[0].action).toBe(racers[1].action);

      // Fire both POSTs together; do not follow redirects so the
      // winner (redirect to bookings) and loser (redirect back with
      // a validation error) stay distinguishable.
      const responses = await Promise.all(racers.map(({ page, action, token }) =>
        page.request.post(action, {
          form: { _token: token },
          maxRedirects: 0,
        })));
      const locations = responses.map((r) => r.headers()['location'] ?? '');
      const statuses = responses.map((r) => r.status());
      expect(statuses.every((s) => s >= 300 && s < 400),
        `expected redirects, got ${statuses.join(',')}`).toBe(true);
      const winners = locations.filter((l) => l.includes('/learn/driving-lessons/bookings'));
      expect(winners.length,
        `exactly one winner expected, locations: ${locations.join(' | ')}`).toBe(1);

      // The winner cancels, freeing the seat for the next run.
      const winnerPage = racers[locations.findIndex((l) => l.includes('/learn/driving-lessons/bookings'))].page;
      await winnerPage.goto('/learn/driving-lessons/bookings');
      const cancelSummary = winnerPage.locator('summary', { hasText: 'Cancel booking' }).first();
      if ((await cancelSummary.count()) > 0) {
        await cancelSummary.click();
        await winnerPage.getByRole('button', { name: 'Confirm cancellation' }).first().click();
        await expect(winnerPage.locator('body')).toContainText(/cancelled/i);
      }
    } finally {
      for (const context of contexts) await context.close();
    }
  });
});
