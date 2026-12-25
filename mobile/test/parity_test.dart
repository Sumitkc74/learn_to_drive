import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:learn_to_drive/Controllers/auth_controller.dart';
import 'package:learn_to_drive/Screens/Learner/common.dart';
import 'package:learn_to_drive/Screens/Learner/parity.dart';
import 'package:learn_to_drive/Screens/Learner/resources.dart';
import 'package:learn_to_drive/Services/api_client.dart';
import 'package:learn_to_drive/Services/learner_api.dart';

void main() {
  tearDown(() {
    LearnerApi.client = apiClient;
    OfflinePackStore.clearMemoryForTest();
    Get.reset();
  });

  test('agenda groups by Nepal date, undated last', () {
    final groups = agendaGroups([
      {'starts_at': '2026-12-25T20:00:00Z'}, // 2026-12-26 in Nepal
      {'starts_at': '2026-12-25T02:00:00Z'},
      {'starts_at': null},
    ], (item) => item['starts_at']);
    expect(groups.keys.toList(), ['2026-12-25', '2026-12-26', '']);
  });

  test('demo session accepts string token and nested user', () {
    final session = normalizeDemoSession({
      'data': {
        'token': 'abc',
        'user': {'id': '7', 'name': 'Demo', 'phone_number': '98'},
      },
    });
    expect(session?.user.id, 7);
    expect(session?.token.accessToken, 'abc');
    expect(session?.token.expiresAt, isNotNull);
    expect(normalizeDemoSession({'data': {}}), isNull);
  });

  test('offline questions read nested quiz shape', () {
    final questions = offlineQuestions({
      'data': {
        'quiz': {
          'questions': [
            {
              'question': 'Stop?',
              'options': ['Yes', 'No'],
              'correct_answer': 'Yes',
            },
          ],
        },
      },
    });
    expect(questions, hasLength(1));
  });

  testWidgets('school filters are sent and compare caps at three', (
    tester,
  ) async {
    final paths = <String>[];
    LearnerApi.client = MockClient((request) async {
      paths.add(request.url.toString());
      if (request.url.path.endsWith('schools-compare')) {
        return http.Response(
          jsonEncode({
            'data': {
              'schools': [
                {'id': 1, 'name': 'Alpha', 'location': 'Pokhara'},
                {'id': 2, 'name': 'Beta', 'min_price': 9000},
              ],
            },
          }),
          200,
        );
      }
      return http.Response(
        jsonEncode({
          'data': {
            'schools': [
              for (var i = 1; i <= 4; i++)
                {'id': i, 'name': 'School $i', 'address': 'Kathmandu'},
            ],
          },
        }),
        200,
      );
    });
    await tester.pumpWidget(const GetMaterialApp(home: SchoolsPage()));
    await tester.pumpAndSettle();
    expect(find.text('School 1'), findsOneWidget);

    await tester.enterText(
      find.widgetWithText(TextField, 'Search schools'),
      'alpha',
    );
    await tester.ensureVisible(find.text('Apply filters'));
    await tester.tap(find.text('Apply filters'));
    await tester.pumpAndSettle();
    expect(paths.last, contains('q=alpha'));

    for (final box in find.byType(Checkbox).evaluate().take(4)) {
      await tester.ensureVisible(find.byWidget(box.widget));
      await tester.tap(find.byWidget(box.widget));
      await tester.pump();
    }
    expect(find.text('Compare (3/3)'), findsOneWidget);
    await tester.ensureVisible(find.text('Compare (3/3)'));
    await tester.tap(find.text('Compare (3/3)'));
    await tester.pumpAndSettle();
    expect(paths.last, contains('schools-compare'));
    expect(paths.last, contains('ids'));
    expect(find.text('Alpha'), findsOneWidget);
    expect(find.textContaining('Rs. 9000'), findsOneWidget);
  });

  testWidgets('library search sends q and shows publish date', (tester) async {
    String? seen;
    LearnerApi.client = MockClient((request) async {
      seen = request.url.toString();
      return http.Response(
        jsonEncode({
          'data': {
            'results': [
              {
                'id': 3,
                'type': 'notice',
                'title': 'Exam notice',
                'category': 'Exam',
                'location': 'Pokhara',
                'publish_at': '2026-12-01T10:00:00Z',
              },
            ],
          },
        }),
        200,
      );
    });
    await tester.pumpWidget(const GetMaterialApp(home: LibrarySearchPage()));
    await tester.enterText(find.byType(TextField), 'exam');
    await tester.tap(find.byIcon(Icons.search));
    await tester.pumpAndSettle();
    expect(seen, contains('library-search'));
    expect(seen, contains('q=exam'));
    expect(find.text('Exam notice'), findsOneWidget);
    expect(find.textContaining('Published: 2026-12-01'), findsOneWidget);
  });

  testWidgets('notice list filters by category/location, original date', (
    tester,
  ) async {
    final paths = <String>[];
    LearnerApi.client = MockClient((request) async {
      paths.add(request.url.toString());
      return http.Response(
        jsonEncode({
          'data': [
            {
              'id': 1,
              'type': 'notice',
              'title': 'Pokhara exam',
              'category': 'Exam',
              'location': 'Pokhara',
              'publish_at': '2026-11-15 09:00:00',
            },
          ],
          'next_page': null,
        }),
        200,
      );
    });
    await tester.pumpWidget(
      const GetMaterialApp(
        home: ResourceListPage(type: 'notice', title: 'Notices'),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.textContaining('Published: 2026-11-15'), findsOneWidget);
    await tester.tap(find.byType(DropdownButton<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Exam').last);
    await tester.pumpAndSettle();
    expect(paths.last, contains('category=Exam'));
  });

  testWidgets('offline quiz runs from cached pack without network', (
    tester,
  ) async {
    OfflinePackStore.save({
      'data': {
        'questions': [
          {
            'text': 'Red light means?',
            'options': {'A': 'Stop', 'B': 'Go'},
            'correct': 'A',
            'explanation': 'Stop at red.',
          },
        ],
      },
    });
    await tester.pumpWidget(const GetMaterialApp(home: OfflinePackPage()));
    await tester.pumpAndSettle();
    expect(find.text('Questions: 1'), findsOneWidget);
    await tester.tap(find.text('Open offline quiz'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('A. Stop'));
    await tester.pump();
    await tester.tap(find.text('Check answer'));
    await tester.pump();
    expect(find.text('Correct.'), findsOneWidget);
    await tester.tap(find.text('Next'));
    await tester.pump();
    expect(find.textContaining('1 / 1'), findsOneWidget);
  });

  testWidgets('flashcard Known mark advances and records progress', (
    tester,
  ) async {
    LearnerApi.client = MockClient(
      (request) async => http.Response(
        jsonEncode({
          'data': [
            {'id': 91, 'title': 'Stop sign', 'description': 'Stop'},
            {'id': 92, 'title': 'Give way', 'description': 'Yield'},
          ],
          'next_page': null,
        }),
        200,
      ),
    );
    await tester.pumpWidget(const GetMaterialApp(home: FlashcardsPage()));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Reveal answer'));
    await tester.pump();
    await tester.tap(find.text('Known'));
    await tester.pumpAndSettle();
    expect(FlashcardProgress.of({'id': 91})?['status'], 'known');
    expect(FlashcardProgress.of({'id': 91})?['interval_days'], 1);
    expect(find.text('Stop sign'), findsNothing);
  });
}
