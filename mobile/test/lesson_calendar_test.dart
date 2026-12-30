import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:learn_to_drive/Screens/Learner/lesson_calendar.dart';
import 'package:learn_to_drive/Services/api_client.dart';
import 'package:learn_to_drive/Services/learner_api.dart';

void main() {
  tearDown(() {
    LearnerApi.client = apiClient;
    Get.reset();
  });
  for (final size in [
    const Size(320, 568),
    const Size(844, 390),
    const Size(1024, 768),
  ]) {
    testWidgets('calendar selects dates and confirms bookings at $size', (
      tester,
    ) async {
      tester.view.physicalSize = size;
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetDevicePixelRatio);
      var booked = 0;
      String? date;
      LearnerApi.client = MockClient((request) async {
        if (request.method == 'POST') {
          expect(request.url.path, endsWith('/courses/7/book'));
          booked++;
          return http.Response('{"message":"Booked"}', 200);
        }
        date = request.url.queryParameters['date'] ?? '2030-03-01';
        return http.Response(
          jsonEncode({
            'data': {
              'date': date,
              'today': '2030-03-01',
              'start': '2030-03-01',
              'end': '2030-04-01',
              'options': {
                'school': {'1': 'Road Academy'},
                'car': [],
                'instructor': [],
              },
              'scopes': ['mine', 'browse'],
              'events': [
                {
                  'id': 7,
                  'title': 'Training car',
                  'schoolName': 'Road Academy',
                  'teacher': 'Asha',
                  'start': '2030-03-06 08:15',
                  'end': '2030-03-06 09:15',
                  'status': booked == 0 ? 'Available' : 'Booked',
                  'price': 800,
                  'kind': 'lesson',
                },
              ],
            },
          }),
          200,
        );
      });
      await tester.pumpWidget(
        GetMaterialApp(
          localizationsDelegates: GlobalMaterialLocalizations.delegates,
          supportedLocales: const [Locale('en', 'US'), Locale('ne', 'NP')],
          locale: size.width == 844
              ? const Locale('ne', 'NP')
              : const Locale('en', 'US'),
          builder: (context, child) => MediaQuery(
            data: MediaQuery.of(
              context,
            ).copyWith(textScaler: const TextScaler.linear(2)),
            child: child!,
          ),
          home: const LessonCalendar(scope: 'browse'),
        ),
      );
      await tester.pumpAndSettle();
      await tester.scrollUntilVisible(find.text('6'), 120);
      await tester.pumpAndSettle();
      await tester.tap(find.text('6'));
      await tester.pumpAndSettle();
      expect(date, '2030-03-06');
      await tester.scrollUntilVisible(find.text('Book this course'), 120);
      await tester.pumpAndSettle();
      await tester.tap(find.text('Book this course'));
      await tester.pumpAndSettle();
      expect(booked, 0);
      final confirm = find.widgetWithText(
        FilledButton,
        'Confirm course booking',
      );
      await tester.ensureVisible(confirm);
      await tester.pumpAndSettle();
      await tester.tap(confirm);
      await tester.pumpAndSettle();
      expect(booked, 1);
      expect(tester.takeException(), isNull);
      await tester.pump(const Duration(seconds: 5));
      await tester.pumpAndSettle();
      await tester.pumpWidget(const SizedBox.shrink());
    });
  }
}
