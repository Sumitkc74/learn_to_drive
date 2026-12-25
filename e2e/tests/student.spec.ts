import { test, expect } from '@playwright/test';

// Student workflow via the one-click demo student (fresh isolated
// Premium account per login; never touches real users).
test.describe('student', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/learn/demo');
    await page.getByRole('button', { name: /Open demo student/ }).click();
    await expect(page).toHaveURL(/\/learn\/account/);
  });

  test('account and bookings pages load', async ({ page }) => {
    await expect(page.locator('body')).toContainText(/demo/i);
    await page.goto('/learn/driving-lessons/bookings');
    await expect(page.locator('body')).toContainText(/booking/i);
  });

  test('practice session: start, answer, graded result', async ({ page }) => {
    await page.goto('/learn/practice');
    await page.getByRole('button', { name: /Start practising/ }).click();
    await expect(page).toHaveURL(/\/learn\/practice\/\d+/);
    // Answer "A" (first radio) for every question on the page.
    const groups = await page.locator('input[type="radio"][value="A"]').all();
    expect(groups.length).toBeGreaterThan(0);
    for (const radio of groups) await radio.check();
    await page.getByRole('button', { name: /Check my answers/ }).click();
    await expect(page.locator('body')).toContainText(/correctly/);
  });

  test('student cannot open the admin area', async ({ page }) => {
    const response = await page.goto('/admin');
    expect(response?.status()).not.toBe(200);
  });
});
