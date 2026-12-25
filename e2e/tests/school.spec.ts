import { test, expect } from '@playwright/test';

// School workflow: public browsing for guests, plus the staff centre
// when a real school-staff account is provided via env (the demo data
// has no school-staff login, so those tests skip without credentials).
test.describe('school (guest)', () => {
  test('browse schools and open a school detail', async ({ page }) => {
    await page.goto('/learn/schools');
    await expect(page.locator('body')).toContainText('Find your driving school');
    // Detail link lives in the school profile dialog.
    await page.getByRole('button', { name: /View details/ }).first().click();
    const detail = page.getByRole('link', { name: /Full details/ }).first();
    await expect(detail).toBeVisible();
    await detail.click();
    await expect(page).toHaveURL(/\/learn\/schools\/\d+/);
  });

  test('compare schools and browse lessons', async ({ page }) => {
    await page.goto('/learn/schools-compare');
    await expect(page.locator('body')).toContainText(/compare/i);
    await page.goto('/learn/driving-lessons');
    await expect(page.locator('body')).toContainText(/available courses/i);
  });

  test('school centre requires sign-in', async ({ page }) => {
    await page.goto('/learn/school-centre');
    await expect(page).toHaveURL(/login/);
  });
});

test.describe('school (staff)', () => {
  test.skip(!process.env.E2E_SCHOOL_EMAIL, 'Set E2E_SCHOOL_EMAIL/E2E_SCHOOL_PASSWORD for a school-staff account');

  test('staff centre, students and lessons load', async ({ page }) => {
    await page.goto('/learn/login');
    await page.getByLabel(/email/i).fill(process.env.E2E_SCHOOL_EMAIL!);
    await page.getByLabel(/password/i).fill(process.env.E2E_SCHOOL_PASSWORD!);
    await page.getByRole('button', { name: /sign in|log in/i }).click();
    await page.goto('/learn/school-centre');
    await expect(page.locator('body')).toContainText(/school/i);
    await page.goto('/learn/instructor/lessons');
    await expect(page.locator('body')).toContainText(/lesson/i);
  });
});
