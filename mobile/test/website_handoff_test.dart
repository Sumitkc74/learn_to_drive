import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:get_storage/get_storage.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:learn_to_drive/Screens/Learner/common.dart';
import 'package:learn_to_drive/Services/api_client.dart';
import 'package:learn_to_drive/Services/learner_api.dart';

/// Jan 1 2027 review Track C: the calendar "Continue on website"
/// handoff must carry scope/date to the shared mobile/handoff
/// endpoint (the backend already validates calendar_scope/date);
/// this call previously did not compile against website().
void main() {
  tearDown(() {
    LearnerApi.client = apiClient;
    Get.reset();
  });

  testWidgets('website handoff sends calendar scope and date', (tester) async {
    await GetStorage.init();
    final bodies = <Map<String, dynamic>>[];
    LearnerApi.client = MockClient((request) async {
      expect(request.method, 'POST');
      expect(request.url.path, endsWith('/mobile/handoff'));
      bodies.add(jsonDecode(request.body) as Map<String, dynamic>);
      // Untrusted URL: SafeLinks blocks it instead of launching.
      return http.Response(
        jsonEncode({
          'data': {'url': 'https://example.invalid/handoff'},
        }),
        200,
      );
    });

    await tester.pumpWidget(const GetMaterialApp(home: Scaffold()));
    await website(
      'calendar',
      calendarScope: 'browse',
      calendarDate: '2030-03-06',
    );
    await tester.pump();

    expect(bodies, hasLength(1));
    expect(bodies.single['destination'], 'calendar');
    expect(bodies.single['calendar_scope'], 'browse');
    expect(bodies.single['calendar_date'], '2030-03-06');
    expect(bodies.single.containsKey('attempt_id'), isFalse);
  });

  testWidgets('website handoff omits calendar fields for other pages', (
    tester,
  ) async {
    await GetStorage.init();
    Map<String, dynamic>? body;
    LearnerApi.client = MockClient((request) async {
      body = jsonDecode(request.body) as Map<String, dynamic>;
      return http.Response(
        jsonEncode({
          'data': {'url': 'https://example.invalid/handoff'},
        }),
        200,
      );
    });

    await tester.pumpWidget(const GetMaterialApp(home: Scaffold()));
    await website('practice.attempt', attemptId: 7);
    await tester.pump();

    expect(body?['attempt_id'], 7);
    expect(body?.containsKey('calendar_scope'), isFalse);
    expect(body?.containsKey('calendar_date'), isFalse);
  });
}
