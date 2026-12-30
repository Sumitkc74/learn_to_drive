import 'dart:convert';
import 'dart:ui' show Size;

import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:learn_to_drive/Screens/Learner/common.dart';
import 'package:learn_to_drive/Screens/Learner/driving.dart';
import 'package:learn_to_drive/Screens/Learner/parity.dart';
import 'package:learn_to_drive/Services/api_client.dart';
import 'package:learn_to_drive/Services/learner_api.dart';

const label = 'Sample data, not provided by this school';

void main() {
  tearDown(() {
    LearnerApi.client = apiClient;
    Get.reset();
  });

  test('sampleDataLabel renders the exact label only when present', () {
    expect(
      sampleDataLabel({'sample_data': true, 'sample_data_label': label}),
      label,
    );
    // Public/listed data: flag off, label null -> nothing invented.
    expect(
      sampleDataLabel({'sample_data': false, 'sample_data_label': null}),
      '',
    );
    expect(sampleDataLabel({'name': 'Alpha'}), '');
    expect(sampleDataLabel(null), '');
    // Flag set but label missing: exact backend wording, never bare.
    expect(sampleDataLabel({'sample_data': true}), label);
  });

  test('school summary labels sample schools and hides null prices', () {
    final sample = schoolSummary({
      'name': 'Alpha',
      'address': 'Pokhara',
      'package_14_price_paisa': 500000,
      'sample_data': true,
      'sample_data_label': label,
    });
    expect(sample, contains(label));
    expect(sample, contains('Rs. 5000'));

    final listed = schoolSummary({
      'name': 'Beta',
      'address': 'Kathmandu',
      'package_14_price_paisa': null,
      'package_30_price_paisa': null,
      'sample_data': false,
      'sample_data_label': null,
    });
    expect(listed, isNot(contains(label)));
    expect(listed, isNot(contains('Rs.')));
  });

  test('course subtitle labels sample data, omits hidden price/instructor', () {
    final sample = courseSubtitle({
      'starts_at': '2026-12-30T04:00:00Z',
      'instructor': {'name': 'Sample Instructor'},
      'price_npr': 9000,
      'school': {
        'name': 'Alpha',
        'sample_data': true,
        'sample_data_label': label,
      },
    });
    expect(sample, contains(label));
    expect(sample, contains('Rs. 9000'));

    final listed = courseSubtitle({
      'starts_at': '2026-12-30T04:00:00Z',
      'instructor': null,
      'price_npr': null,
      'sample_data': false,
      'sample_data_label': null,
      'school': {'name': 'Beta'},
      'vehicle': null,
    });
    expect(listed, isNot(contains(label)));
    expect(listed, isNot(contains('Rs.')));
    expect(
      courseTitle({
        'school': {'name': 'Beta'},
        'vehicle': null,
      }),
      'Beta',
    );
  });

  testWidgets('schools list shows label once, only for the sample school', (
    tester,
  ) async {
    LearnerApi.client = MockClient(
      (request) async => http.Response(
        jsonEncode({
          'data': {
            'schools': [
              {
                'id': 1,
                'name': 'Alpha',
                'address': 'Pokhara',
                'package_14_price_paisa': 500000,
                'sample_data': true,
                'sample_data_label': label,
              },
              {
                'id': 2,
                'name': 'Beta',
                'address': 'Kathmandu',
                'package_14_price_paisa': null,
                'sample_data': false,
                'sample_data_label': null,
              },
            ],
          },
        }),
        200,
      ),
    );
    tester.view.physicalSize = const Size(1200, 3000);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(const GetMaterialApp(home: SchoolsPage()));
    await tester.pumpAndSettle();
    expect(find.textContaining(label), findsOneWidget);
    expect(find.textContaining('Rs. 5000'), findsOneWidget);
    expect(find.textContaining('sample_data'), findsNothing);
  });

  testWidgets('compare shows label, not raw sample fields', (tester) async {
    LearnerApi.client = MockClient(
      (request) async => http.Response(
        jsonEncode({
          'data': {
            'schools': [
              {
                'id': 1,
                'name': 'Alpha',
                'location': 'Pokhara',
                'sample_data': true,
                'sample_data_label': label,
              },
              {'id': 2, 'name': 'Beta', 'location': 'Kathmandu'},
            ],
          },
        }),
        200,
      ),
    );
    await tester.pumpWidget(
      const GetMaterialApp(home: SchoolComparePage(ids: [1, 2])),
    );
    await tester.pumpAndSettle();
    expect(find.text(label), findsOneWidget);
    expect(find.textContaining('sample_data'), findsNothing);
  });

  Map<String, dynamic> detailPayload({
    required bool sample,
    required bool withPeople,
    bool hidePrice = false,
  }) => {
    'data': {
      'school': {
        'name': 'Alpha',
        'address': 'Pokhara',
        'phone': '',
        'practice': false,
        'package_14_price_paisa': sample && !hidePrice ? 500000 : null,
        'package_30_price_paisa': null,
        'class_start_time': '07:00',
        'class_end_time': '18:00',
        'sample_data': sample,
        'sample_data_label': sample ? label : null,
      },
      'enrollment': null,
      'instructors': withPeople
          ? [
              {
                'name': 'Sample Instructor',
                'sample_data': true,
                'sample_data_label': label,
              },
            ]
          : [],
      'vehicles': withPeople
          ? [
              {
                'name': 'Sample Car',
                'registration': null,
                'transmission': 'manual',
                'instructor': null,
                'sample_data': true,
                'sample_data_label': label,
              },
            ]
          : [],
      'slots': [],
      'incoming_swap_requests': [],
      'outgoing_swap_requests': [],
      'my_packages': [],
    },
  };

  testWidgets('school detail labels school, instructor, vehicle and price', (
    tester,
  ) async {
    LearnerApi.client = MockClient(
      (request) async => http.Response(
        jsonEncode(detailPayload(sample: true, withPeople: true)),
        200,
      ),
    );
    tester.view.physicalSize = const Size(1200, 3000);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(GetMaterialApp(home: schoolDetailPage(1)));
    await tester.pumpAndSettle();
    // School header + instructor + vehicle + package price (the
    // vehicle label shares its subtitle line with the transmission).
    expect(find.textContaining(label), findsNWidgets(4));
    expect(find.text('Sample Instructor'), findsOneWidget);
    expect(find.textContaining('Sample Car'), findsOneWidget);
  });

  testWidgets('school detail hides unconfirmed instructors/vehicles', (
    tester,
  ) async {
    LearnerApi.client = MockClient(
      (request) async => http.Response(
        jsonEncode(detailPayload(sample: false, withPeople: false)),
        200,
      ),
    );
    await tester.pumpWidget(GetMaterialApp(home: schoolDetailPage(2)));
    await tester.pumpAndSettle();
    expect(find.text(label), findsNothing);
    expect(find.text('Instructors'), findsNothing);
    expect(find.text('Vehicles'), findsNothing);
    expect(find.text('Price not set yet'), findsOneWidget);
  });

  test('package price line: sample hidden price shows no price line', () {
    final sample = {'sample_data': true, 'sample_data_label': label};
    // Hidden sample price: no "Price not set yet", no invented price;
    // the picker renders the sample label in its place.
    expect(packagePriceLine(sample, null), isNull);
    expect(packagePriceLine(sample, 500000), 'Price: Rs. 5000');
    // Real school without a price keeps the not-set wording.
    expect(
      packagePriceLine({'sample_data': false, 'sample_data_label': null}, null),
      'Price not set yet',
    );
    expect(packagePriceLine({'name': 'Beta'}, 900000), 'Price: Rs. 9000');
  });

  testWidgets('package picker labels sample data when price is hidden', (
    tester,
  ) async {
    LearnerApi.client = MockClient(
      (request) async => http.Response(
        jsonEncode(
          detailPayload(sample: true, withPeople: false, hidePrice: true),
        ),
        200,
      ),
    );
    tester.view.physicalSize = const Size(1200, 3000);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(GetMaterialApp(home: schoolDetailPage(1)));
    await tester.pumpAndSettle();
    expect(find.text('Class packages'), findsOneWidget);
    expect(find.text('Price not set yet'), findsNothing);
    expect(find.textContaining('Rs.'), findsNothing);
    // School header label + picker label standing in for the price.
    expect(find.text(label), findsNWidgets(2));
    expect(find.text('Book package'), findsNothing);
  });
}
