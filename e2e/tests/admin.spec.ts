import { test, expect } from '@playwright/test';

// Admin workflow via the read-only demo admin: pages must load and
// mutations must be refused.
test.describe('admin (demo, read-only)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/learn/demo');
    await page.getByRole('button', { name: /Open read-only demo admin/ }).click();
    await expect(page).toHaveURL(/\/admin/);
  });

  test('dashboard and schools management load', async ({ page }) => {
    await expect(page.locator('body')).toContainText(/admin|dashboard/i);
    await page.goto('/admin/schools');
    await expect(page.locator('body')).toContainText(/school/i);
    await page.goto('/admin/lesson-bookings');
    await expect(page.locator('body')).toContainText(/booking/i);
  });

  test('mutating request is refused with 403', async ({ page }) => {
    const token = await page.locator('input[name="_token"]').first().getAttribute('value');
    const response = await page.request.post('/admin/backups', {
      form: { _token: token ?? '' },
    });
    expect(response.status()).toBe(403);
  });
});
