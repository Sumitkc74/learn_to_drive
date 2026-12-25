# Flutter physical-device verification checklist (item 8)

Status: **blocked on hardware** — no physical Android or iOS device, no
macOS/Xcode host, and no Flutter SDK in the build VM (checked 25 Dec 2026:
`flutter`/`dart` are not installed there). Nothing in this file has been
run on a real phone yet. It is the exact list to work through when a
device is available; tick items only with the device, OS version and
build recorded.

What is already verified without hardware:

- `mobile/test/` — 11 test files (API security, session persistence,
  network limits, parity, responsive layout, flashcards, school
  workflows, splash lifecycle, student records, learner practice).
  Last recorded run: `docs/mobile-toolchain.md` (analysis clean, debug
  APK built). Re-run `flutter analyze` and `flutter test` before any
  device session; those numbers age.
- Android manifest (`mobile/android/app/src/main/AndroidManifest.xml`):
  INTERNET permission only, `usesCleartextTraffic="false"`,
  `allowBackup="false"`, `learntodrive://return` intent filter.
  Cleartext is re-enabled only in the debug manifest.
- iOS (`mobile/ios/Runner/Info.plist`): `learntodrive` URL scheme,
  deployment target 15.0, bundle id `com.sumitkc74.learn_to_drive`.
  `NSPhotoLibraryUsageDescription` was missing while
  `setting_controller.dart` opens the gallery picker — iOS terminates
  the app in that case — and was added 25 Dec 2026 (gallery only; the
  app never opens the camera, so no camera key). Unverified on device.
- API base URL is a build define (`API_BASE_URL`, trailing `/api/`
  required; emulator default `http://10.0.2.2:8000/api/` in
  `mobile/lib/Services/globals.dart`). Release builds must pass the
  HTTPS production URL; HTTP is rejected outside debug
  (`docs/mobile-security.md`).

## Before connecting a device

- [ ] Record: device model, OS version, Flutter/Dart versions
      (`flutter --version`), git revision, and the exact
      `--dart-define=API_BASE_URL=...` used.
- [ ] `flutter doctor -v` clean for the target platform; Android SDK
      licences accepted; JDK 17 selected (see `mobile/README.md`).
- [ ] Backend reachable from the phone: same LAN for a local server
      (use the computer's LAN address, not `10.0.2.2`), or the HTTPS
      production API. Confirm from the phone browser first.
- [ ] Use a disposable learner account, never the admin account.

## Android (physical)

- [ ] USB debugging on, `flutter devices` lists the phone,
      `flutter run -d <device-id>` installs and launches; splash
      screen shows, then home.
- [ ] Cold start, warm start, and start after force-stop; session
      survives an app restart (encrypted storage) and is gone after
      sign-out.
- [ ] Sign in, wrong password, expired-session behaviour, sign out;
      401 from the server returns to login.
- [ ] Browser sign-in return: `learntodrive://return` resumes the app
      and carries no credentials (custom scheme, not a verified HTTPS
      app link — confirm no other app on the device claims it).
- [ ] Profile photo: gallery picker opens, chosen image uploads,
      denied-permission path is understandable. (Android system picker
      needs no storage permission; confirm no permission prompt is
      expected.)
- [ ] Practice, mock exam, flashcards, schools list/detail, notices,
      offline pack download and offline quiz with aeroplane mode on.
- [ ] Nepali language switch, enlarged system font, dark mode,
      rotation on every main screen; keyboard does not cover inputs.
- [ ] Slow network / server asleep: loading states and plain-English
      errors, no raw exception text, no infinite spinner.
- [ ] Release build: `flutter build apk --release` (or app bundle)
      with private release signing — never the debug key — installs
      over the debug build only after uninstall (signature change),
      and rejects an HTTP API URL.

## iOS (physical, needs macOS + Xcode)

- [ ] Signing identity and provisioning profile for
      `com.sumitkc74.learn_to_drive`; build installs on the device via
      Xcode/`flutter run`.
- [ ] Same functional pass as Android: launch, session persistence
      across restart (Keychain), sign in/out, 401 handling.
- [ ] Profile photo: the photo-library permission prompt shows
      "Choose a profile photo from your photo library."; allow and
      deny paths both behave; this is the first real test of the
      usage-description key added above.
- [ ] `learntodrive://return` from Safari resumes the app.
- [ ] Safe areas (notch/Dynamic Island), rotation, enlarged Dynamic
      Type, dark mode, Nepali text rendering.
- [ ] Aeroplane-mode offline quiz from a downloaded pack.
- [ ] Archive build (TestFlight or ad hoc) installs and launches;
      version/build numbers from `mobile/pubspec.yaml` (currently
      `1.0.0+1`) bumped before any store submission.

## Blocked / not claimed

- No physical Android run, no iOS build, no store submission has
  happened. Emulator and widget tests do not prove Keychain,
  permission prompts, deep-link claiming, or release signing.
- Payment returns and email verification on device remain unverified
  (also noted in `docs/mobile-toolchain.md`).
