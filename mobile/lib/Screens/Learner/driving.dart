import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:learn_to_drive/Services/learner_api.dart';
import 'package:learn_to_drive/Services/session.dart';
import 'common.dart';
import 'lesson_calendar.dart';
import 'parity.dart';

// Native parity with the web driving flows: courses with held-seat
// states, bookings, school detail with class packages and swaps, and
// guest sample questions. All times Nepal time.

const practiceNotice =
    'Practice mode. This action updates your account and notifications. Payments are simulated, and practice bookings do not reserve a real seat or contact a school.';

Widget practiceNoticeCard() => Card(
  child: Padding(
    padding: const EdgeInsets.all(12),
    child: Text(practiceNotice.tr),
  ),
);

Widget demoNote(Map<String, dynamic> data) =>
    data['demo_scenarios_enabled'] == true
    ? Card(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Text(
            'Reviewing the demo? A practice course is kept bookable for reviewers, with simulated payments and no real seat reserved. If the sample data looks used, an administrator can reset it from the admin dashboard.'
                .tr,
          ),
        ),
      )
    : const SizedBox.shrink();

// Demo note for login/home, driven by /configuration like the web note.
class DemoNote extends StatelessWidget {
  const DemoNote({super.key});
  @override
  Widget build(BuildContext context) => FutureBuilder<Map<String, dynamic>>(
    future: LearnerApi.call('configuration'),
    builder: (context, snapshot) {
      final data = snapshot.data?['data'];
      if (data is! Map<String, dynamic>) return const SizedBox.shrink();
      return Column(
        children: [
          demoNote(data),
          if (data['demo_scenarios_enabled'] == true)
            TextButton(
              onPressed: () => Get.to(coursesPage),
              child: Text('See bookable practice courses'.tr),
            ),
        ],
      );
    },
  );
}

final _inFlight = <String>{};

Future<void> drivingAction(
  String path,
  VoidCallback refresh, {
  String method = 'POST',
  Map<String, dynamic>? data,
}) async {
  // Duplicate-submit guard: a double tap or retry while the first
  // request is in flight is ignored; the server is idempotent too.
  final key = '$method $path ${data ?? ''}';
  if (!_inFlight.add(key)) return;
  try {
    await learnerAction(() async {
      final result = await LearnerApi.call(path, method: method, data: data);
      Get.snackbar('Success'.tr, (result['message'] ?? 'Saved.').toString().tr);
      refresh();
    });
  } finally {
    _inFlight.remove(key);
  }
}

String courseTitle(Map course) => [
  course['school']?['name'],
  course['vehicle']?['name'],
].where((part) => (part ?? '').toString().isNotEmpty).join(' · ');

String courseSubtitle(Map course) => [
  nepalTimeLabel(course['starts_at']),
  if ((course['meeting_point'] ?? '').toString().isNotEmpty)
    course['meeting_point'],
  if (course['instructor'] != null) course['instructor']['name'],
  // Unconfirmed prices are hidden by the backend (null): show no
  // price line rather than an invented or "Rs. null" one.
  if (course['price_npr'] != null) 'Rs. ${course['price_npr']}',
  if (course['practice'] == true) 'Practice mode'.tr,
  if (firstSampleDataLabel([
    course,
    course['school'],
    course['vehicle'],
    course['instructor'],
  ]).isNotEmpty)
    firstSampleDataLabel([
      course,
      course['school'],
      course['vehicle'],
      course['instructor'],
    ]),
].where((line) => line.toString().isNotEmpty).join('\n');

Widget coursesPage() => LearnerDataPage(
  title: 'Available courses',
  path: 'learner/courses',
  builder: (result, refresh) {
    final data = result['data'];
    final busy = <int>{};
    return [
      demoNote(data),
      if (((data['courses'] as List?) ?? const []).any(
        (c) => c['practice'] == true,
      ))
        practiceNoticeCard(),
      Text('All course times are shown in Nepal time.'.tr),
      if (Session.isAuthenticated) calendarTile('browse'),
      if (((data['courses'] as List?) ?? const []).isEmpty)
        Text('No upcoming courses are available right now'.tr),
      AgendaList(
        items: (data['courses'] as List?) ?? const [],
        dateOf: (course) =>
            course['starts_at'] ?? course['start_at'] ?? course['date'],
        cardOf: (course) => Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(courseTitle(course), style: const TextStyle(fontSize: 18)),
                Text(courseSubtitle(course)),
                if (course['seat_held'] == true)
                  Text(
                    course['held_for_me'] == true
                        ? '${'This seat is held for you until'.tr} ${nepalTimeLabel(course['held_until'])}'
                        : '${'This seat is held for the next learner in line until'.tr} ${nepalTimeLabel(course['held_until'])}',
                  ),
                if (course['waitlist'] != null)
                  Text(
                    '${course['waitlist']['status'].toString().tr} · ${'You are number'.tr} ${course['waitlist']['position']}',
                  ),
                Wrap(
                  spacing: 12,
                  children: [
                    if (!Session.isAuthenticated)
                      Text(
                        course['seat_held'] == true
                            ? 'Seat held'.tr
                            : course['booked'] == true
                            ? 'Sign in to join the waitlist'.tr
                            : 'Sign in to book this course'.tr,
                      )
                    else if (course['held_for_me'] == true)
                      ElevatedButton(
                        onPressed: busy.contains(course['id'])
                            ? null
                            : () {
                                busy.add(course['id']);
                                drivingAction(
                                  'learner/courses/${course['id']}/book',
                                  refresh,
                                );
                              },
                        child: Text('Accept seat offer'.tr),
                      )
                    else if (course['seat_held'] == true)
                      ElevatedButton(
                        onPressed: null,
                        child: Text('Seat held'.tr),
                      )
                    else if (course['booked'] == true)
                      if (course['waitlist'] == null)
                        ElevatedButton(
                          onPressed: busy.contains(course['id'])
                              ? null
                              : () {
                                  busy.add(course['id']);
                                  drivingAction(
                                    'learner/courses/${course['id']}/waitlist',
                                    refresh,
                                    data: {'action': 'join'},
                                  );
                                },
                          child: Text('Join the waitlist'.tr),
                        )
                      else
                        TextButton(
                          onPressed: busy.contains(course['id'])
                              ? null
                              : () {
                                  busy.add(course['id']);
                                  drivingAction(
                                    'learner/courses/${course['id']}/waitlist',
                                    refresh,
                                    data: {'action': 'leave'},
                                  );
                                },
                          child: Text('Leave waitlist'.tr),
                        )
                    else
                      ElevatedButton(
                        onPressed: busy.contains(course['id'])
                            ? null
                            : () {
                                busy.add(course['id']);
                                drivingAction(
                                  'learner/courses/${course['id']}/book',
                                  refresh,
                                );
                              },
                        child: Text('Book this course'.tr),
                      ),
                  ],
                ),
              ],
            ),
          ),
        ),
      ),
      learnerTile('Find driving schools', () => Get.to(schoolsPage)),
      if (Session.isAuthenticated)
        learnerTile('My driving bookings', () => Get.to(bookingsPage)),
    ];
  },
);

Widget bookingsPage() => LearnerDataPage(
  title: 'My driving bookings',
  path: 'learner/bookings',
  builder: (result, refresh) {
    final data = result['data'];
    return [
      calendarTile('mine'),
      learnerTile('Browse courses', () => Get.to(coursesPage)),
      if (((data['bookings'] as List?) ?? const []).any(
        (b) => b['practice'] == true,
      ))
        practiceNoticeCard(),
      AgendaList(
        items: (data['bookings'] as List?) ?? const [],
        dateOf: (booking) =>
            booking['lesson']?['starts_at'] ??
            booking['starts_at'] ??
            booking['date'],
        cardOf: (booking) => Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  booking['label'].toString().tr,
                  style: const TextStyle(fontSize: 18),
                ),
                if (booking['lesson'] != null)
                  Text(
                    '${courseTitle(booking['lesson'])}\n${courseSubtitle(booking['lesson'])}',
                  ),
                if (booking['status'] == 'Booked')
                  TextButton(
                    onPressed: () => drivingAction(
                      'learner/bookings/${booking['id']}',
                      refresh,
                      method: 'DELETE',
                    ),
                    child: Text('Cancel booking'.tr),
                  ),
              ],
            ),
          ),
        ),
      ),
      if (((data['waitlist'] as List?) ?? const []).isNotEmpty)
        Text('Waitlist'.tr, style: const TextStyle(fontSize: 20)),
      for (final entry in ((data['waitlist'] as List?) ?? const []))
        ListTile(
          title: Text(
            entry['lesson'] == null
                ? entry['status'].toString().tr
                : courseTitle(entry['lesson']),
          ),
          subtitle: Text(
            [
              entry['status'].toString().tr,
              if (entry['held_until'] != null)
                '${'Accept by'.tr} ${nepalTimeLabel(entry['held_until'])}',
              if (entry['lesson'] != null)
                nepalTimeLabel(entry['lesson']['starts_at']),
              if (sampleDataLabel(entry).isNotEmpty) sampleDataLabel(entry),
              if (entry['lesson'] != null &&
                  sampleDataLabel(entry['lesson']).isNotEmpty)
                sampleDataLabel(entry['lesson']),
            ].join('\n'),
          ),
        ),
    ];
  },
);

Widget schoolsPage() => const SchoolsPage();

/// Price line for the class-package picker, or null when no price
/// line should show. A hidden (null) price on sample data shows
/// the sample-data label instead (rendered by the picker), never
/// "Price not set yet" and never an invented price; that wording
/// is only for a real school that has not set a price.
String? packagePriceLine(dynamic school, dynamic pricePaisa) {
  if (pricePaisa != null) {
    return '${'Price'.tr}: Rs. ${(pricePaisa / 100).toStringAsFixed(0)}';
  }
  return sampleDataLabel(school).isNotEmpty ? null : 'Price not set yet'.tr;
}

class _PackagePicker extends StatefulWidget {
  const _PackagePicker({
    required this.schoolId,
    required this.data,
    required this.refresh,
  });
  final int schoolId;
  final Map<String, dynamic> data;
  final VoidCallback refresh;
  @override
  State<_PackagePicker> createState() => _PackagePickerState();
}

class _PackagePickerState extends State<_PackagePicker> {
  int days = 14;
  int minutes = 60;
  String? time;
  bool busy = false;
  late final TextEditingController start;

  @override
  void initState() {
    super.initState();
    start = TextEditingController(text: widget.data['package_start'] ?? '');
  }

  @override
  void dispose() {
    start.dispose();
    super.dispose();
  }

  Future<void> reload() async {
    await Get.off(
      () => schoolDetailPage(
        widget.schoolId,
        days: days,
        minutes: minutes,
        start: start.text,
      ),
    );
  }

  Future<void> submit(String path, Map<String, dynamic> data) async {
    if (busy) return;
    setState(() => busy = true);
    await drivingAction(path, widget.refresh, data: data);
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) {
    final school = widget.data['school'];
    final price = days == 14
        ? school['package_14_price_paisa']
        : school['package_30_price_paisa'];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text('Class packages'.tr, style: const TextStyle(fontSize: 20)),
        if (packagePriceLine(school, price) != null)
          Text(packagePriceLine(school, price)!),
        // Sample label stands in for a hidden sample price, and
        // accompanies a shown sample price.
        if (sampleDataLabel(school).isNotEmpty) Text(sampleDataLabel(school)),
        Wrap(
          spacing: 8,
          children: [
            for (final option in [14, 30])
              ChoiceChip(
                label: Text('$option ${'days'.tr}'),
                selected: days == option,
                onSelected: busy
                    ? null
                    : (_) {
                        setState(() => days = option);
                        reload();
                      },
              ),
            for (final option in [30, 60])
              ChoiceChip(
                label: Text('$option ${'minutes'.tr}'),
                selected: minutes == option,
                onSelected: busy
                    ? null
                    : (_) {
                        setState(() => minutes = option);
                        reload();
                      },
              ),
          ],
        ),
        TextField(
          controller: start,
          enabled: !busy,
          decoration: InputDecoration(
            labelText: 'Start date (Nepal time)'.tr,
            hintText: 'YYYY-MM-DD',
            border: const OutlineInputBorder(),
          ),
          onSubmitted: (_) => reload(),
        ),
        Text(
          '${'Class hours'.tr}: ${school['class_start_time']}–${school['class_end_time']}',
        ),
        Wrap(
          spacing: 8,
          children: [
            for (final slot in widget.data['slots'])
              ChoiceChip(
                label: Text(
                  slot['locked'] == true
                      ? '${slot['time']} · ${'Locked'.tr}'
                      : '${slot['time']} · ${slot['seats_left']} ${'seats left'.tr}',
                ),
                selected: time == slot['time'],
                onSelected: busy || slot['locked'] == true
                    ? null
                    : (_) => setState(() => time = slot['time']),
              ),
          ],
        ),
        if (Session.isAuthenticated && price != null)
          ElevatedButton(
            onPressed: busy || time == null
                ? null
                : () => submit('learner/schools/${widget.schoolId}/packages', {
                    'days': days,
                    'start_date': start.text,
                    'daily_time': time,
                    'session_minutes': minutes,
                  }),
            child: Text((busy ? 'Saving...' : 'Book package').tr),
          ),
        if (Session.isAuthenticated && time != null)
          TextButton(
            onPressed: busy
                ? null
                : () => submit(
                    'learner/schools/${widget.schoolId}/packages/swap-request',
                    {
                      'days': days,
                      'start_date': start.text,
                      'daily_time': time,
                      'session_minutes': minutes,
                    },
                  ),
            child: Text('Request swap'.tr),
          ),
      ],
    );
  }
}

Widget schoolDetailPage(
  int id, {
  int days = 14,
  int minutes = 60,
  String? start,
}) => LearnerDataPage(
  title: 'School details',
  path:
      'learner/schools/$id?package_days=$days&package_minutes=$minutes${start == null ? '' : '&package_start=$start'}',
  builder: (result, refresh) {
    final data = result['data'];
    final school = data['school'];
    return [
      demoNote(data),
      if (school['practice'] == true) practiceNoticeCard(),
      Text(school['name'], style: const TextStyle(fontSize: 24)),
      if (sampleDataLabel(school).isNotEmpty) Text(sampleDataLabel(school)),
      if ((school['address'] ?? '').toString().isNotEmpty)
        Text(school['address']),
      if ((school['phone'] ?? '').toString().isNotEmpty) Text(school['phone']),
      if (data['enrollment'] != null)
        Text(
          '${'Enrollment'.tr}: ${data['enrollment']['status'].toString().tr}',
        ),
      if (Session.isAuthenticated && data['enrollment']?['active'] != true)
        ElevatedButton(
          onPressed: () => drivingAction('learner/schools/$id/enroll', refresh),
          child: Text('Enroll'.tr),
        ),
      // Unconfirmed instructors/vehicles are hidden by the backend
      // for public users: no heading or rows when none are sent.
      if (((data['instructors'] as List?) ?? const []).isNotEmpty)
        Text('Instructors'.tr, style: const TextStyle(fontSize: 20)),
      for (final instructor in ((data['instructors'] as List?) ?? const []))
        ListTile(
          title: Text(instructor['name']),
          subtitle: sampleDataLabel(instructor).isEmpty
              ? null
              : Text(sampleDataLabel(instructor)),
        ),
      if (((data['vehicles'] as List?) ?? const []).isNotEmpty)
        Text('Vehicles'.tr, style: const TextStyle(fontSize: 20)),
      for (final vehicle in ((data['vehicles'] as List?) ?? const []))
        ListTile(
          title: Text(vehicle['name']),
          subtitle: Text(
            [
              if (vehicle['registration'] != null) vehicle['registration'],
              if (vehicle['transmission'] != null) vehicle['transmission'],
              if (vehicle['instructor'] != null) vehicle['instructor']['name'],
              if (firstSampleDataLabel([
                vehicle,
                vehicle['instructor'],
              ]).isNotEmpty)
                firstSampleDataLabel([vehicle, vehicle['instructor']]),
            ].join(' · '),
          ),
        ),
      _PackagePicker(schoolId: id, data: data, refresh: refresh),
      for (final swap in data['incoming_swap_requests'])
        Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  '${'Swap request from'.tr} ${swap['requester_first_name']}',
                ),
                Wrap(
                  spacing: 12,
                  children: [
                    TextButton(
                      onPressed: () => drivingAction(
                        'learner/schools/$id/packages/swap-requests/${swap['id']}/accept',
                        refresh,
                      ),
                      child: Text('Accept'.tr),
                    ),
                    TextButton(
                      onPressed: () => drivingAction(
                        'learner/schools/$id/packages/swap-requests/${swap['id']}/decline',
                        refresh,
                      ),
                      child: Text('Decline'.tr),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ),
      for (final swap in data['outgoing_swap_requests'])
        Text('${'Swap request'.tr}: ${swap['status'].toString().tr}'),
      for (final package in data['my_packages'])
        Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  '${package['days']} ${'days'.tr} · ${package['daily_time']} · ${package['session_minutes']} ${'minutes'.tr} · ${package['status'].toString().tr}',
                ),
                for (final appointment in package['appointments'])
                  Text(
                    '${nepalTimeLabel(appointment['starts_at'])} · ${appointment['status'].toString().tr}',
                  ),
                if (package['status'] == 'Active')
                  TextButton(
                    onPressed: () => drivingAction(
                      'learner/schools/$id/packages/${package['id']}/cancel',
                      refresh,
                    ),
                    child: Text('Cancel package'.tr),
                  ),
              ],
            ),
          ),
        ),
      learnerTile('Available courses', () => Get.to(coursesPage)),
    ];
  },
);

// Guest sample questions: 5 random, reveal answer, nothing recorded.
class SampleQuestionsPage extends StatefulWidget {
  const SampleQuestionsPage({super.key});
  @override
  State<SampleQuestionsPage> createState() => _SampleQuestionsPageState();
}

class _SampleQuestionsPageState extends State<SampleQuestionsPage> {
  late Future<Map<String, dynamic>> result;
  final revealed = <int>{};

  @override
  void initState() {
    super.initState();
    load();
  }

  void load() {
    setState(() {
      revealed.clear();
      result = LearnerApi.call(
        'learner/sample-questions?language=${Get.locale?.languageCode ?? 'en'}',
      );
    });
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('Sample questions'.tr)),
    body: FutureBuilder<Map<String, dynamic>>(
      future: result,
      builder: (context, snapshot) {
        if (snapshot.hasError) {
          return Center(
            child: TextButton(onPressed: load, child: Text('Retry'.tr)),
          );
        }
        if (!snapshot.hasData) {
          return const Center(child: CircularProgressIndicator());
        }
        final questions = snapshot.data!['data']['questions'] as List;
        return ListView(
          padding: const EdgeInsets.all(16),
          children: [
            for (final q in questions)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(q['question'], style: const TextStyle(fontSize: 18)),
                      for (final option in (q['options'] as Map).entries)
                        Text('${option.key}. ${option.value}'),
                      if (revealed.contains(q['id']))
                        Text(
                          '${'Correct answer'.tr}: ${q['correct']}${(q['explanation'] ?? '').toString().isEmpty ? '' : '\n${q['explanation']}'}',
                        )
                      else
                        TextButton(
                          onPressed: () =>
                              setState(() => revealed.add(q['id'])),
                          child: Text('Show answer'.tr),
                        ),
                    ],
                  ),
                ),
              ),
            ElevatedButton(
              onPressed: load,
              child: Text('New sample questions'.tr),
            ),
          ],
        );
      },
    ),
  );
}
