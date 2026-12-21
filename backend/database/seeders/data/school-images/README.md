# School images

Illustrative AI-generated practice-yard scenes (Dec 2026), seeded by
`DemoScenarioSeeder::ensureSchoolImages()` as the logo/photo for schools
that have none, so listings show a real image instead of a fallback icon.
They are not photos of the named schools, and the schools page says the
details are a practice demo. A school's own uploaded logo always wins:
the seeder only fills an empty logo collection.

- `kantipur.jpg` — Kantipur Driving Centre: silver training car between cones
- `himalayan.jpg` — Himalayan Motor Driving School: white training car, hills behind
- `manandhar.jpg` — Manandhar Driving Center: red training car reversing around cones
- `valley-top.jpg` — Valley Top Motor Driving Centre: row of training cars
- `budhathoki.jpg` — Budhathoki Driving School: blue training car on a cone course

Gallery scenes (seeded by `ensureSchoolGallery()` as three rotated
photos per school, only into an empty gallery, to exercise the
sideways scroll):

- `gallery-yard.jpg` — training car doing a figure-eight around cones
- `gallery-cabin.jpg` — learner and instructor inside a training car
- `gallery-row.jpg` — three training cars parked in a row
- `gallery-parking.jpg` — reversing into a marked parking bay
