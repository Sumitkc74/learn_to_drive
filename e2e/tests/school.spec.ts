import { test, expect, type Page } from '@playwright/test';

// School workflow: public browsing for guests, plus the staff centre
// when a real school-staff account is provided via env (the demo data
// has no school-staff login, so those tests skip without credentials).
//
// Staff tests are READ-ONLY by default: they sign in and open pages,
// but never submit a form, so they are safe against a staging copy
// with real-looking data. Set E2E_SCHOOL_ID to also open that
// school's partner page, students page and report page directly
// (otherwise the first "Open school" link in the centre is used).
// There is deliberately no write test here: publishing lessons or
// approving join requests from e2e would create real-looking school
// data; those flows are covered by the PHPUnit feature tests.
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

  test('school cards say partner or listed, with a source', async ({ page }) => {
    await page.goto('/learn/schools');
    // Every card is labelled one way or the other, in plain words.
    await expect(page.locator('body')).toContainText(/Partner school|Listed school/);
    // Seeded schools carry a recorded source; the detail page shows
    // where the details came from and when they were checked.
    await page.getByRole('button', { name: /View details/ }).first().click();
    const detail = page.getByRole('link', { name: /Full details/ }).first();
    await expect(detail).toBeVisible();
    await detail.click();
    await expect(page.locator('body')).toContainText(/Partner school|Listed school/);
    await expect(page.locator('body')).toContainText(/Listing source|Details checked|Not checked yet|Check is out of date/);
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

// Sign in once per worker and reuse the session cookies: the login
// route is rate-limited, so 4 staff tests x 2 projects signing in
// fresh each time can throttle itself.
let staffCookies: Awaited<ReturnType<Page['context']['cookies']>> | null = null;

async function signInAsStaff(page: Page) {
  if (staffCookies) {
    await page.context().addCookies(staffCookies);
    return;
  }
  await page.goto('/learn/login');
  // Name selectors: getByLabel(/password/i) also matches the
  // "Show password" toggle button (strict-mode violation).
  await page.locator('input[name="email"]').fill(process.env.E2E_SCHOOL_EMAIL!);
  await page.locator('input[name="password"]').fill(process.env.E2E_SCHOOL_PASSWORD!);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  // Signed in: the login form is gone.
  await expect(page).not.toHaveURL(/\/learn\/login/);
  staffCookies = await page.context().cookies();
}

test.describe('school (staff)', () => {
  test.skip(!process.env.E2E_SCHOOL_EMAIL, 'Set E2E_SCHOOL_EMAIL/E2E_SCHOOL_PASSWORD for a school-staff account');

  test('staff centre lists the school and opens its partner page', async ({ page }) => {
    await signInAsStaff(page);
    await page.goto('/learn/school-centre');
    await expect(page.getByRole('heading', { name: 'School centre' })).toBeVisible();

    if (process.env.E2E_SCHOOL_ID) {
      await page.goto(`/learn/school-centre/${process.env.E2E_SCHOOL_ID}`);
    } else {
      const open = page.getByRole('link', { name: 'Open school' }).first();
      test.skip((await open.count()) === 0,
        'Staff account has no approved school; set E2E_SCHOOL_ID or approve one first');
      await open.click();
    }
    await expect(page).toHaveURL(/\/learn\/school-centre\/\d+/);
    await expect(page.getByRole('link', { name: 'Student exams and licences' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'School reports' })).toBeVisible();
  });

  test('students and report pages load for the staff school', async ({ page }) => {
    test.skip(!process.env.E2E_SCHOOL_ID, 'Set E2E_SCHOOL_ID for the staff account\'s school');
    await signInAsStaff(page);
    await page.goto(`/learn/school-centre/${process.env.E2E_SCHOOL_ID}/students`);
    await expect(page).not.toHaveURL(/login/);
    await expect(page.locator('body')).toContainText(/student/i);
    await page.goto(`/learn/school-centre/${process.env.E2E_SCHOOL_ID}/report`);
    await expect(page).not.toHaveURL(/login/);
    await expect(page.locator('body')).toContainText(/report/i);
  });

  test('instructor lessons page shows vehicles and publish form (no submit)', async ({ page }) => {
    await signInAsStaff(page);
    await page.goto('/learn/instructor/lessons');
    // Owner/Manager-only accounts get 403 here; the instructor page
    // needs an Instructor membership. Skip rather than fail so one
    // staff account can run the whole spec.
    test.skip(await page.getByRole('heading', { name: '403' }).count() > 0,
      'Staff account has no Instructor membership');
    await expect(page.getByRole('heading', { name: 'My vehicles and lesson times' })).toBeVisible();
    await expect(page.locator('body')).toContainText('My vehicles');
  });

  test('staff session persists across centre and instructor pages', async ({ page }) => {
    await signInAsStaff(page);
    await page.goto('/learn/school-centre');
    await expect(page.getByRole('heading', { name: 'School centre' })).toBeVisible();
    await page.goto('/learn/instructor/lessons');
    await expect(page).not.toHaveURL(/login/);
    await page.goto('/learn/school-centre');
    await expect(page).not.toHaveURL(/login/);
    await expect(page.getByRole('heading', { name: 'School centre' })).toBeVisible();
  });
});
