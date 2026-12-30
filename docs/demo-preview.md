# Local demo preview

Explicitly run from `backend/`:

```powershell
php artisan db:seed --class=DemoPreviewSeeder
```

Only local/testing environments are accepted. This seeder is not called by the
default DatabaseSeeder. Existing records and edits are preserved on repeat runs.
Demo records are labelled `[DEMO]`; linked school rows belong to demo accounts.

Six login accounts are created at `demo.{role}@example.test`, with roles `owner`,
`manager`, `instructor`, `student`, `student2` and `premium`. Their generated
password is in `backend/storage/app/private/demo-preview-accounts.json`. The file
is private and must not be committed or deployed. Existing demo passwords are
not reset by rerunning the seeder.

- Existing admin: inspect users, schools, content, support and school payments.
- Demo owner/manager: School centre → approved demo school → classes and records.
- Demo instructor: My school → My vehicles and lesson times.
- Demo student: My driving bookings, attendance and exam/licence records.
- Demo premium: preview the Premium interface; live chatbot still requires Gemini.

Includes an approved fictional Kathmandu school and pending fictional Pokhara
school, two cars, six lesson slots (including a matching-price reschedule option), bookings, an entirely simulated paid receipt,
a course/batch, three classes, attendance, exam attempts, previous categories,
notifications, support requests, notices, draft questions, tutorials and sample
PDF documents. Existing traffic-sign/vision images and practice questions remain.
Tutorial links lead to local practice rather than pretending to be real videos.

No money is collected, emails sent, official notices fabricated, or accounts
granted platform administrator access. Coordinates represent demonstration
locations, not real businesses. The invoice gateway `demo` cannot initiate a real
payment. Do not deploy this local database as production data.

For the optional non-destructive baseline reset, see [School learning tools](school-learning-tools.md).
## Repeatable booking scenarios

`DemoScenarioSeeder` is the narrow, deployment-safe counterpart to the local
preview above. It maintains exactly three reviewer scenarios on a real
approved school (Nepal Driving Center when present) with plain school,
instructor, and vehicle names: one future available course, one future full
course with one learner on the waitlist, and one private session in
`PriceProposed` at NPR 1,500. Schools default to practice booking mode, so
confirmation screens show the practice notice and payments are simulated;
an admin can switch a school to live booking mode when it is ready for real
reservations.

It is opt-in. Set `DEMO_SCENARIOS_ENABLED=true` only on a demo deployment; the
container entrypoint then runs it on every boot. Re-running restores consumed
scenarios and rolls dates forward once they are within 48 hours, without
duplicating rows. Leave it unset or `false` on a real deployment.

The scenario accounts are `demo.scenario.instructor@example.test`,
`demo.scenario.booked@example.test`, `demo.scenario.waitlist@example.test`, and
`demo.scenario.proposal@example.test`. They receive a random password unless
`DEMO_SCENARIO_PASSWORD` is set in the deployment environment; when set, that
password is applied to all four accounts on each run so reviewers can sign in.
Never commit that password.

## Premium demo AI caps

Demo accounts using the Premium learner study chat are capped more tightly
than real Premium users, so a public demo cannot spend the whole Gemini
allowance. Per Nepal calendar day, whichever limit is reached first applies:

- **5 AI chat calls per demo session**
  (`DEMO_AI_PER_SESSION_DAILY_LIMIT`, default `5`).
- **50 AI chat calls across all demo sessions combined**
  (`DEMO_AI_ALL_DEMOS_DAILY_LIMIT`, default `50`).

The defaults live in `backend/config/demo.php`; set the environment variables
in the deployment environment to change them. Only pending and successful
calls count toward the caps — failed provider calls and blocked attempts do
not consume demo allowance. These caps are in addition to the ordinary
per-user and global learner-chat caps, and they apply only to demo accounts
using the learner chat.
