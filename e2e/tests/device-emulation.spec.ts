import { test, expect } from '@playwright/test';

// Small-screen device-emulation audit (Slice 1, 25 Dec 2026): the
// phone substitute for the physical-device checklist in
// docs/pwa-offline-physical-checklist.md. Emulation proves layout,
// touch targets, manifest/service-worker behaviour and offline
// fallback in Chromium; it cannot prove install prompts, iOS Safari
// behaviour, cache eviction or push delivery on real hardware.
const PAGES = [
  '/',
  '/learn/practice',
  '/learn/library',
  '/learn/sign-flashcards',
  '/learn/schools',
  '/learn/driving-lessons',
  '/learn/premium',
  '/learn/login',
  '/learn/register',
  '/learn/offline',
  '/learn/demo',
];
const WIDTHS = [
  { name: '360', viewport: { width: 360, height: 740 }, deviceScaleFactor: 2 },
  { name: '390', viewport: { width: 390, height: 844 }, deviceScaleFactor: 3 },
];

for (const device of WIDTHS) {
  test.describe(`device emulation ${device.name}px`, () => {
    test('no horizontal overflow and 44px touch targets', async ({ browser, baseURL }) => {
      const context = await browser.newContext({
        viewport: device.viewport,
        deviceScaleFactor: device.deviceScaleFactor,
        isMobile: true,
        hasTouch: true,
      });
      const page = await context.newPage();
      for (const path of PAGES) {
        const response = await page.goto(baseURL + path, { waitUntil: 'load' });
        expect(response?.status(), path).toBe(200);
        const audit = await page.evaluate(() => {
          const small: string[] = [];
          document
            .querySelectorAll('a,button,input,select,textarea,[role=button],label,summary')
            .forEach((el) => {
              const r = el.getBoundingClientRect();
              const s = getComputedStyle(el);
              if (s.display === 'none' || s.visibility === 'hidden' || r.width === 0 || r.height === 0) return;
              if ((el as HTMLInputElement).type === 'hidden') return;
              // Checkbox/radio inputs sit inside a 44px label, which
              // is the real tap target; inline text links are exempt
              // from the 44px rule (WCAG target-size exception).
              if ((el as HTMLInputElement).type === 'checkbox' || (el as HTMLInputElement).type === 'radio') return;
              if (el.tagName === 'A' && s.display === 'inline') return;
              // Closed <details> panels keep ghost layout boxes in
              // Chromium; only count elements actually on screen.
              if (r.bottom < 0 || r.right < 0 || r.left > innerWidth) return;
              if (el.closest('details:not([open])') && el.tagName !== 'SUMMARY') return;
              if (r.height < 44 || r.width < 24) {
                small.push(`${el.tagName}.${el.className} ${Math.round(r.width)}x${Math.round(r.height)} ${(el.textContent || '').trim().slice(0, 30)}`);
              }
            });
          return {
            overflow: document.documentElement.scrollWidth > innerWidth + 1,
            small,
            viewportMeta: document.querySelector('meta[name=viewport]')?.getAttribute('content'),
          };
        });
        expect(audit.overflow, `${path} horizontal overflow`).toBe(false);
        expect(audit.small, `${path} small touch targets`).toEqual([]);
        expect(audit.viewportMeta).toContain('viewport-fit=cover');
      }
      await context.close();
    });

    test('header fits and drawer links are visible when tapped open', async ({ browser, baseURL }) => {
      const context = await browser.newContext({
        viewport: device.viewport,
        deviceScaleFactor: device.deviceScaleFactor,
        isMobile: true,
        hasTouch: true,
      });
      const page = await context.newPage();
      await page.goto(baseURL + '/', { waitUntil: 'load' });
      const header = await page.evaluate(() => {
        const brand = document.querySelector('.brand') as HTMLElement;
        const theme = document.querySelector('.theme-toggle') as HTMLElement;
        return {
          brandClipped: brand.scrollWidth > brand.clientWidth + 1,
          themeWidth: Math.round(theme.getBoundingClientRect().width),
        };
      });
      expect(header.brandClipped).toBe(false);
      expect(header.themeWidth).toBeGreaterThanOrEqual(44);

      const toggle = page.locator('[data-nav-toggle]');
      const box = await toggle.boundingBox();
      expect(box).not.toBeNull();
      await page.touchscreen.tap(box!.x + box!.width / 2, box!.y + box!.height / 2);
      await expect(toggle).toHaveAttribute('aria-expanded', 'true');
      const drawer = await page.evaluate(() => {
        const nav = document.querySelector('#main-nav') as HTMLElement;
        const link = nav.querySelector('a:not(.button)') as HTMLElement;
        return {
          background: getComputedStyle(nav).backgroundColor,
          linkColor: getComputedStyle(link).color,
        };
      });
      // Regression: drawer links were #292929 on a #292929 drawer.
      expect(drawer.linkColor).not.toBe(drawer.background);
      await context.close();
    });
  });
}

test('PWA install criteria and offline cached/fallback pages', async ({ browser, baseURL }) => {
  const context = await browser.newContext({
    viewport: { width: 390, height: 844 },
    deviceScaleFactor: 3,
    isMobile: true,
    hasTouch: true,
  });
  const page = await context.newPage();
  await page.goto(baseURL + '/', { waitUntil: 'load' });

  const pwa = await page.evaluate(async () => {
    const manifest = await (await fetch('/manifest.webmanifest')).json();
    const iconStatuses: number[] = [];
    for (const icon of manifest.icons) iconStatuses.push((await fetch(icon.src)).status);
    const registration = await navigator.serviceWorker.ready;
    return {
      name: manifest.name,
      shortName: manifest.short_name,
      startUrl: manifest.start_url,
      scope: manifest.scope,
      display: manifest.display,
      iconSizes: manifest.icons.map((i: { sizes: string }) => i.sizes),
      iconStatuses,
      swState: registration.active?.state,
      appleCapable: document
        .querySelector('meta[name=apple-mobile-web-app-capable]')
        ?.getAttribute('content'),
    };
  });
  expect(pwa.name).toBeTruthy();
  expect(pwa.shortName).toBeTruthy();
  expect(pwa.startUrl).toBe('/');
  expect(pwa.scope).toBe('/');
  expect(pwa.display).toBe('standalone');
  expect(pwa.iconSizes).toContain('192x192');
  expect(pwa.iconSizes).toContain('512x512');
  expect(pwa.iconStatuses.every((s) => s === 200)).toBe(true);
  await expect
    .poll(
      () => page.evaluate(async () => (await navigator.serviceWorker.ready).active?.state),
      { timeout: 10_000 },
    )
    .toBe('activated');
  expect(pwa.appleCapable).toBe('yes');

  // Visit a cacheable page online, then prove it is really stored
  // (regression: a late response.clone() silently cached nothing).
  await page.goto(baseURL + '/learn/practice', { waitUntil: 'load' });
  await expect
    .poll(
      async () =>
        page.evaluate(async () => {
          for (const key of await caches.keys()) {
            const cache = await caches.open(key);
            if (await cache.match('/learn/practice')) return true;
          }
          return false;
        }),
      { timeout: 10_000 },
    )
    .toBe(true);

  await context.setOffline(true);
  await page.goto(baseURL + '/learn/practice', { waitUntil: 'load' });
  await expect(page.locator('body')).toContainText(/How would you like to practise/i);
  await page.goto(baseURL + '/learn/premium', { waitUntil: 'load' });
  await expect(page.locator('body')).toContainText(/You are offline/i);
  await context.setOffline(false);
  await context.close();
});
