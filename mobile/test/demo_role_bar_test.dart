import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:learn_to_drive/Controllers/auth_controller.dart';
import 'package:learn_to_drive/Screens/Learner/common.dart';
import 'package:learn_to_drive/Screens/Learner/demo_role_bar.dart';
import 'package:learn_to_drive/Services/api_client.dart';
import 'package:learn_to_drive/Services/learner_api.dart';
import 'package:learn_to_drive/Services/session.dart';
import 'package:learn_to_drive/models/access_token_model.dart';
import 'package:learn_to_drive/models/current_user_model.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    FlutterSecureStorage.setMockInitialValues({});
    currentUser = CurrentUser();
    accessToken = AccessToken();
  });

  tearDown(() {
    LearnerApi.client = apiClient;
    currentUser = CurrentUser();
    accessToken = AccessToken();
    Get.reset();
  });

  void signInAsDemo(String role) {
    currentUser = CurrentUser(id: 7, name: 'Demo', demoRole: role);
    accessToken = AccessToken(
      accessToken: 'test-only',
      expiresAt: DateTime.now().add(const Duration(hours: 1)).toIso8601String(),
    );
  }

  // Records API paths; demo login returns a session for the role in
  // the path, account returns the minimum the home tab renders.
  List<String> mockApi() {
    final paths = <String>[];
    LearnerApi.client = MockClient((request) async {
      paths.add(request.url.path);
      if (request.url.path.contains('demo-login/')) {
        final role = request.url.path.split('/').last;
        return http.Response(
          jsonEncode({
            'message': 'Signed in to the demo.',
            'data': {
              'token': 'test-only-$role',
              'user': {
                'id': 9,
                'name': 'Demo $role',
                'email': 'demo@example.test',
                'phone_number': '9800000000',
                'role': role == 'admin' ? 'Admin' : 'User',
                'demo_role': role,
              },
            },
          }),
          200,
        );
      }
      if (request.url.path.endsWith('learner/account')) {
        return http.Response(
          jsonEncode({
            'data': {
              'premium': false,
              'user': {'name': 'Demo'},
              'progress': {
                'sessions': 0,
                'answered': 0,
                'streak': 0,
                'accuracy': 0,
                'week': [],
              },
              'next_step': {
                'label': 'Practice',
                'action': 'practice',
                'reason': 'Start',
                'topic': '',
              },
              'attempts': [],
              'next_page': null,
            },
          }),
          200,
        );
      }
      return http.Response(jsonEncode({'data': {}}), 200);
    });
    return paths;
  }

  Future<void> pumpLearnerPage(WidgetTester tester) async {
    tester.view.physicalSize = const Size(1200, 3000);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      GetMaterialApp(
        home: LearnerDataPage(
          title: 'Account',
          path: 'learner/account',
          builder: (result, refresh) => [const Text('Page body')],
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  // Flush the success/sign-out snackbar timer before the test ends.
  Future<void> flushSnackbar(WidgetTester tester) async {
    await tester.pump(const Duration(seconds: 5));
    await tester.pumpAndSettle();
  }

  test('demo session marks the requested role and persists it', () {
    // Every backend demo role is accepted, in chooser order.
    expect(CurrentUser.demoRoles, [
      'learner',
      'premium',
      'owner',
      'instructor',
      'admin',
    ]);
    for (final role in CurrentUser.demoRoles) {
      expect(CurrentUser.validDemoRole(role), role);
      expect(CurrentUser.fromJson({'id': 1, 'demo_role': role}).isDemo, isTrue);
    }
    // The legacy 'student' kind canonicalizes to 'premium', as on
    // the backend, including in persisted sessions.
    expect(CurrentUser.validDemoRole('student'), 'premium');
    final session = normalizeDemoSession({
      'data': {
        'token': 'abc',
        'user': {'id': 7, 'name': 'Demo', 'role': 'User'},
      },
    }, demoRole: 'student');
    expect(session?.user.demoRole, 'premium');
    expect(session?.user.isDemo, isTrue);
    final restored = CurrentUser.fromJson(session!.user.toJson());
    expect(restored.demoRole, 'premium');
    // Unknown roles never mark a session as demo.
    expect(
      CurrentUser.fromJson({'id': 1, 'demo_role': 'superuser'}).isDemo,
      isFalse,
    );
    expect(CurrentUser(id: 1, role: 'Admin').isDemo, isFalse);
  });

  testWidgets('bar shows role and fires switch, reset and exit', (
    tester,
  ) async {
    final taps = <String>[];
    await tester.pumpWidget(
      GetMaterialApp(
        home: Scaffold(
          body: DemoRoleBar(
            role: 'admin',
            onSwitchRole: (role) => taps.add('switch:$role'),
            onReset: () => taps.add('reset'),
            onExit: () => taps.add('exit'),
          ),
        ),
      ),
    );
    expect(find.text('Demo: Read-only Admin'), findsOneWidget);
    // Switch opens a chooser of all five supported roles, with the
    // current role checked.
    await tester.tap(find.text('Switch role'));
    await tester.pumpAndSettle();
    for (final label in [
      'Learner',
      'Premium learner',
      'School owner',
      'Instructor',
      'Read-only Admin',
    ]) {
      expect(find.text(label), findsOneWidget, reason: label);
    }
    expect(find.byIcon(Icons.check), findsOneWidget);
    await tester.tap(find.text('Instructor'));
    await tester.pumpAndSettle();
    // Picking the current role again fires nothing.
    await tester.tap(find.text('Switch role'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Read-only Admin'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Reset'));
    await tester.tap(find.text('Exit'));
    expect(taps, ['switch:instructor', 'reset', 'exit']);
  });

  testWidgets('bar buttons are disabled while busy', (tester) async {
    var taps = 0;
    await tester.pumpWidget(
      GetMaterialApp(
        home: Scaffold(
          body: DemoRoleBar(
            role: 'premium',
            busy: true,
            onSwitchRole: (_) => taps++,
            onReset: () => taps++,
            onExit: () => taps++,
          ),
        ),
      ),
    );
    expect(find.text('Demo: Premium learner'), findsOneWidget);
    await tester.tap(find.text('Switch role'));
    await tester.pumpAndSettle();
    expect(find.text('Instructor'), findsNothing);
    await tester.tap(find.text('Reset'));
    await tester.tap(find.text('Exit'));
    expect(taps, 0);
  });

  testWidgets('learner page shows the bar only for demo sessions', (
    tester,
  ) async {
    mockApi();
    // Real account: no bar.
    currentUser = CurrentUser(id: 3, name: 'Real', role: 'User');
    accessToken = AccessToken(accessToken: 'test-only');
    await pumpLearnerPage(tester);
    expect(find.text('Page body'), findsOneWidget);
    expect(find.textContaining('Demo:'), findsNothing);
    expect(find.text('Switch role'), findsNothing);

    // Demo account: bar above the page body. A persisted legacy
    // 'student' session shows as its canonical 'premium' role.
    signInAsDemo('student');
    await pumpLearnerPage(tester);
    expect(find.text('Demo: Premium learner'), findsOneWidget);
    expect(find.text('Switch role'), findsOneWidget);
    expect(find.text('Reset'), findsOneWidget);
    expect(find.text('Exit'), findsOneWidget);
  });

  testWidgets('switch chooser signs in to the picked demo role', (
    tester,
  ) async {
    final paths = mockApi();
    signInAsDemo('premium');
    await pumpLearnerPage(tester);
    await tester.tap(find.text('Switch role'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('School owner'));
    await tester.pumpAndSettle();
    expect(paths.where((p) => p.contains('demo-login/')), [
      '/api/learner/demo-login/owner',
    ]);
    expect(currentUser.demoRole, 'owner');
    expect(find.text('Demo: School owner'), findsOneWidget);
    await flushSnackbar(tester);
  });

  testWidgets('reset signs in to the same demo role again', (tester) async {
    final paths = mockApi();
    signInAsDemo('instructor');
    await pumpLearnerPage(tester);
    expect(find.text('Demo: Instructor'), findsOneWidget);
    await tester.tap(find.text('Reset'));
    await tester.pumpAndSettle();
    expect(paths.where((p) => p.contains('demo-login/')), [
      '/api/learner/demo-login/instructor',
    ]);
    expect(currentUser.demoRole, 'instructor');
    expect(Session.isAuthenticated, isTrue);
    await flushSnackbar(tester);
  });

  testWidgets('exit signs out to the login screen', (tester) async {
    mockApi();
    signInAsDemo('learner');
    await pumpLearnerPage(tester);
    expect(find.text('Demo: Learner'), findsOneWidget);
    await tester.tap(find.text('Exit'));
    await tester.pumpAndSettle();
    expect(Session.isAuthenticated, isFalse);
    expect(currentUser.demoRole, isNull);
    expect(find.textContaining('Demo:'), findsNothing);
    expect(find.text('Demo student'), findsOneWidget);
    await flushSnackbar(tester);
  });
}
