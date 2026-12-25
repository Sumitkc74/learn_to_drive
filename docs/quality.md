# Test results and performance methodology

This page records measured quality numbers with the date and method
behind each one. Numbers are only added here after they have actually
been measured; if a figure is not listed, it has not been measured
yet. Re-measure before quoting a figure as current.

## Automated tests and coverage

- Runner: PHPUnit (backend feature and unit tests), run in CI on
  every push. Locally:

  ```powershell
  cd backend
  php -d memory_limit=512M vendor/bin/phpunit
  ```

- Coverage method: CI runs PHPUnit with PCOV
  (`--coverage-text`, `--coverage-clover=coverage.xml`, coverage
  source = `backend/app` per `phpunit.xml`). The measured
  line-coverage percentage is printed in each CI run's summary and
  the Clover report is uploaded as the `coverage` artifact, so any
  run's numbers can be checked against its artifact.
- Measured **Dec 23, 2026** (CI run #16): **89.34% lines**
  (8,628/9,658), 71.44% methods, 43.08% classes. Line coverage is
  the headline figure; class coverage is lower because many classes
  are only partly exercised.

Coverage measures which lines ran during tests, not whether the
assertions are strong. Behaviour is covered separately by feature
tests, including authenticated workflow smoke tests for the student,
school-owner and admin roles (login destination, key pages return
200 for the right role, other roles denied), demo-account isolation
and read-only demo admin tests, offline-pack tests (public content
only, version, no personal data), and PWA tests (manifest validity,
192/512/maskable icons, service worker registration).

## Lighthouse / PageSpeed (mobile)

- Method: Google PageSpeed Insights, mobile form factor (Moto G
  Power emulation, slow 4G throttling), run against the live site.
  Scores are Performance / Accessibility / Best Practices / SEO.
- Schools page, measured **Dec 24, 2026**: **99 / 100 / 96 / 100**.
- Demo page, measured **Dec 24, 2026**: **100 in each category**.

PageSpeed scores vary between runs with network and server load,
and the live demo runs on small free-tier hosting, so treat a single
run as a snapshot, not a guarantee. Re-run PageSpeed on the page in
question before citing a score, and record the new date here when
you do.
