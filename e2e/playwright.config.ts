import { defineConfig, devices } from '@playwright/test';

// Base URL defaults to a local server; override with E2E_BASE_URL.
// Demo logins create isolated demo accounts, so only point this at
// local/staging unless demo data on that instance is acceptable.
// School-staff tests additionally need E2E_SCHOOL_EMAIL /
// E2E_SCHOOL_PASSWORD for a real school-staff account (none exists in
// the demo data); they skip cleanly when unset.
export default defineConfig({
  testDir: './tests',
  timeout: 60_000,
  retries: process.env.CI ? 1 : 0,
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    baseURL: process.env.E2E_BASE_URL || 'http://127.0.0.1:8000',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'] } },
    { name: 'mobile', use: { ...devices['Pixel 7'] } },
  ],
});
