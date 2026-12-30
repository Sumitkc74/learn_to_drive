import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:learn_to_drive/Services/learner_api.dart';
import 'package:learn_to_drive/Services/api_client.dart';
import 'package:learn_to_drive/Screens/Learner/common.dart';
import 'package:learn_to_drive/Screens/Learner/schools.dart';

void main() {
  tearDown(() {
    LearnerApi.client = apiClient;
    Get.reset();
  });
  testWidgets('form retains values and reveals server field errors', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(568, 320);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    LearnerApi.client = MockClient(
      (_) async => http.Response(
        jsonEncode({
          'message': 'Please check your details.',
          'errors': {
            'email': ['Enter a valid email address.'],
          },
        }),
        422,
      ),
    );
    await tester.pumpWidget(
      GetMaterialApp(
        builder: (context, child) => MediaQuery(
          data: MediaQuery.of(
            context,
          ).copyWith(textScaler: const TextScaler.linear(2)),
          child: child!,
        ),
        home: const LearnerFormPage(
          title: 'Apply as a driving school',
          path: 'school-centre/apply',
          fields: {
            'email': 'Email',
            'name': 'School name',
            'phone': 'Phone number',
          },
        ),
      ),
    );
    final email = find.byType(TextField).first;
    await tester.enterText(email, 'incomplete');
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.byType(ElevatedButton));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Continue'));
    await tester.pumpAndSettle();
    expect(find.text('Enter a valid email address.'), findsOneWidget);
    expect(find.text('incomplete'), findsOneWidget);
    await tester.enterText(email, 'learner@example.com');
    await tester.pumpAndSettle();
    expect(find.text('Enter a valid email address.'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  for (final size in [
    const Size(320, 568),
    const Size(568, 320),
    const Size(740, 360),
    const Size(844, 390),
    const Size(768, 1024),
    const Size(1024, 768),
  ]) {
    for (final role in ['Owner', 'Manager', 'Instructor', 'Student']) {
      testWidgets('school dashboard for $role fits $size at 200%', (
        tester,
      ) async {
        tester.view.physicalSize = size;
        tester.view.devicePixelRatio = 1;
        addTearDown(tester.view.resetPhysicalSize);
        addTearDown(tester.view.resetDevicePixelRatio);
        LearnerApi.client = MockClient(
          (_) async => http.Response(
            jsonEncode({
              'data': {
                'school': {
                  'name':
                      'Kathmandu Valley Driving School and Road Safety Academy',
                },
                'member': {'role': role},
                'courses': [
                  {
                    'title': 'Driving practice',
                    'description': 'Training on local roads',
                  },
                ],
                'batches': [],
                'sessions': [],
                'progress': [],
                'session_pages': {'current_page': 1, 'last_page': 1},
              },
            }),
            200,
          ),
        );
        await tester.pumpWidget(
          GetMaterialApp(
            builder: (context, child) => MediaQuery(
              data: MediaQuery.of(
                context,
              ).copyWith(textScaler: const TextScaler.linear(2)),
              child: child!,
            ),
            home: schoolPage(1),
          ),
        );
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull);
        final target = find.text('Class schedule and attendance');
        await tester.scrollUntilVisible(target, 120);
        await tester.pumpAndSettle();
        expect(target, findsOneWidget);
        expect(tester.takeException(), isNull);
        await tester.pumpWidget(const SizedBox.shrink());
      });
    }
    testWidgets('learner content fits $size with enlarged bilingual text', (
      tester,
    ) async {
      tester.view.physicalSize = size;
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetDevicePixelRatio);
      LearnerApi.client = MockClient(
        (_) async => http.Response('{"data":{}}', 200),
      );
      var tapped = false;
      await tester.pumpWidget(
        GetMaterialApp(
          builder: (context, child) => MediaQuery(
            data: MediaQuery.of(
              context,
            ).copyWith(textScaler: const TextScaler.linear(2)),
            child: child!,
          ),
          home: LearnerDataPage(
            title: 'Student exams and licences',
            path: 'school-centre',
            builder: (_, refresh) => [
              Text('Long school and student information ' * 8),
              Text('विद्यार्थीका परीक्षा र अनुमतिपत्र ' * 8),
              learnerTile(
                'View exam information and previous licence categories',
                () => tapped = true,
                subtitle: 'student.with.a.long.email.address@example.com',
              ),
            ],
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      await tester.scrollUntilVisible(
        find.text('View exam information and previous licence categories'),
        150,
      );
      await tester.pumpAndSettle();
      await tester.tap(
        find.text('View exam information and previous licence categories'),
      );
      await tester.pumpAndSettle();
      expect(tapped, isTrue);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    });
  }
}
