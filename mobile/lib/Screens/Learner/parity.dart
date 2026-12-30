import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:get_storage/get_storage.dart';
import 'package:learn_to_drive/Services/learner_api.dart';

import 'common.dart';
import 'driving.dart';
import 'resources.dart';

// Web-parity surfaces added against these API contracts (backend may
// still be landing, so every payload read below is defensive):
//   GET learner/schools?q&location&transmission&min_price&max_price&courses_available
//   GET learner/schools-compare?ids[]=&ids[]=&ids[]=
//   GET learner/library-search?q=
//   GET learner/offline-pack
// Native push is intentionally not implemented here: there is no
// Firebase/FCM or APNs setup or credentials in this app, so push
// notifications are blocked until that is provisioned.

String _schoolPrice(Map<String, dynamic> school) {
  final direct = learnerField(school, [
    'min_price',
    'price',
    'from_price',
    'starting_price',
    'price_npr',
  ]);
  if (direct.isNotEmpty) return 'Rs. $direct';
  for (final key in ['package_14_price_paisa', 'package_30_price_paisa']) {
    final paisa = num.tryParse('${school[key] ?? ''}');
    if (paisa != null && paisa > 0) {
      return 'Rs. ${(paisa / 100).toStringAsFixed(0)}';
    }
  }
  return '';
}

String schoolSummary(Map<String, dynamic> school) => [
  learnerField(school, ['location', 'address', 'city']),
  learnerField(school, ['transmission', 'transmissions']),
  _schoolPrice(school),
  if (learnerField(school, [
    'courses_available',
    'available_courses',
  ]).isNotEmpty)
    '${learnerField(school, ['courses_available', 'available_courses'])} ${'courses available'.tr}',
  if (school['practice'] == true) 'Practice mode'.tr,
  sampleDataLabel(school),
  learnerField(school, ['enrollment_status']),
].where((line) => line.isNotEmpty).join('\n');

class SchoolsPage extends StatefulWidget {
  const SchoolsPage({super.key});
  @override
  State<SchoolsPage> createState() => _SchoolsPageState();
}

class _SchoolsPageState extends State<SchoolsPage> {
  final q = TextEditingController();
  final location = TextEditingController();
  final minPrice = TextEditingController();
  final maxPrice = TextEditingController();
  String transmission = '';
  bool coursesAvailable = false;
  bool busy = false;
  String? error;
  Map<String, dynamic> data = const {};
  List<Map<String, dynamic>> schools = const [];
  final compareIds = <int>{};

  @override
  void initState() {
    super.initState();
    load();
  }

  @override
  void dispose() {
    for (final c in [q, location, minPrice, maxPrice]) {
      c.dispose();
    }
    super.dispose();
  }

  String get _path {
    final params = <String, String>{
      if (q.text.trim().isNotEmpty) 'q': q.text.trim(),
      if (location.text.trim().isNotEmpty) 'location': location.text.trim(),
      if (transmission.isNotEmpty) 'transmission': transmission,
      if (minPrice.text.trim().isNotEmpty) 'min_price': minPrice.text.trim(),
      if (maxPrice.text.trim().isNotEmpty) 'max_price': maxPrice.text.trim(),
      if (coursesAvailable) 'courses_available': '1',
    };
    return params.isEmpty
        ? 'learner/schools'
        : 'learner/schools?${Uri(queryParameters: params).query}';
  }

  Future<void> load() async {
    if (busy) return;
    setState(() {
      busy = true;
      error = null;
    });
    try {
      final result = await LearnerApi.call(_path);
      if (!mounted) return;
      setState(() {
        data = result['data'] is Map
            ? Map<String, dynamic>.from(result['data'])
            : const {};
        schools = learnerItems(result, ['schools', 'items', 'results']);
        compareIds.removeWhere(
          (id) => !schools.any((s) => int.tryParse('${s['id']}') == id),
        );
      });
    } catch (e) {
      if (mounted) setState(() => error = e.toString());
    }
    if (mounted) setState(() => busy = false);
  }

  void toggleCompare(int? id, bool selected) {
    if (id == null) return;
    setState(() {
      if (!selected) {
        compareIds.remove(id);
      } else if (compareIds.length >= 3) {
        Get.snackbar(
          'Compare schools'.tr,
          'You can compare up to 3 schools.'.tr,
        );
      } else {
        compareIds.add(id);
      }
    });
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('Find driving schools'.tr)),
    body: ListView(
      padding: const EdgeInsets.all(16),
      children: [
        demoNote(data),
        TextField(
          controller: q,
          decoration: InputDecoration(
            labelText: 'Search schools'.tr,
            border: const OutlineInputBorder(),
          ),
          onSubmitted: (_) => load(),
        ),
        const SizedBox(height: 12),
        TextField(
          controller: location,
          decoration: InputDecoration(
            labelText: 'Location'.tr,
            border: const OutlineInputBorder(),
          ),
          onSubmitted: (_) => load(),
        ),
        const SizedBox(height: 12),
        DropdownButtonFormField<String>(
          initialValue: transmission,
          decoration: InputDecoration(
            labelText: 'Transmission'.tr,
            border: const OutlineInputBorder(),
          ),
          items: [
            DropdownMenuItem(value: '', child: Text('Any'.tr)),
            DropdownMenuItem(value: 'manual', child: Text('Manual'.tr)),
            DropdownMenuItem(value: 'automatic', child: Text('Automatic'.tr)),
          ],
          onChanged: busy
              ? null
              : (v) => setState(() => transmission = v ?? ''),
        ),
        const SizedBox(height: 12),
        Row(
          children: [
            Expanded(
              child: TextField(
                controller: minPrice,
                keyboardType: TextInputType.number,
                decoration: InputDecoration(
                  labelText: 'Minimum price (Rs.)'.tr,
                  border: const OutlineInputBorder(),
                ),
              ),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: TextField(
                controller: maxPrice,
                keyboardType: TextInputType.number,
                decoration: InputDecoration(
                  labelText: 'Maximum price (Rs.)'.tr,
                  border: const OutlineInputBorder(),
                ),
              ),
            ),
          ],
        ),
        SwitchListTile(
          title: Text('Only schools with courses available'.tr),
          value: coursesAvailable,
          onChanged: busy ? null : (v) => setState(() => coursesAvailable = v),
        ),
        Wrap(
          spacing: 12,
          children: [
            ElevatedButton(
              onPressed: busy ? null : load,
              child: Text('Apply filters'.tr),
            ),
            TextButton(
              onPressed: busy
                  ? null
                  : () {
                      q.clear();
                      location.clear();
                      minPrice.clear();
                      maxPrice.clear();
                      setState(() {
                        transmission = '';
                        coursesAvailable = false;
                      });
                      load();
                    },
              child: Text('Clear'.tr),
            ),
            ElevatedButton(
              onPressed: compareIds.length < 2
                  ? null
                  : () => Get.to(
                      () => SchoolComparePage(ids: compareIds.toList()),
                    ),
              child: Text('${'Compare'.tr} (${compareIds.length}/3)'),
            ),
          ],
        ),
        if (busy) const Center(child: CircularProgressIndicator()),
        if (error != null) ...[
          Text(error!.tr),
          TextButton(onPressed: load, child: Text('Retry'.tr)),
        ],
        if (!busy && error == null && schools.isEmpty)
          Text('No schools match these filters.'.tr),
        for (final school in schools)
          Card(
            child: ListTile(
              leading: Checkbox(
                value: compareIds.contains(int.tryParse('${school['id']}')),
                onChanged: (v) =>
                    toggleCompare(int.tryParse('${school['id']}'), v == true),
              ),
              title: Text(learnerField(school, ['name', 'title'])),
              subtitle: Text(schoolSummary(school)),
              trailing: const Icon(Icons.chevron_right),
              onTap: int.tryParse('${school['id']}') == null
                  ? null
                  : () => Get.to(
                      () => schoolDetailPage(int.parse('${school['id']}')),
                    ),
            ),
          ),
      ],
    ),
  );
}

class SchoolComparePage extends StatelessWidget {
  const SchoolComparePage({super.key, required this.ids});
  final List<int> ids;

  @override
  Widget build(BuildContext context) {
    final query = ids.map((id) => 'ids%5B%5D=$id').join('&');
    return LearnerDataPage(
      title: 'Compare schools',
      path: 'learner/schools-compare?$query',
      builder: (result, refresh) {
        final schools = learnerItems(result, ['schools', 'compare', 'items']);
        if (schools.isEmpty) {
          return [Text('Nothing to compare yet.'.tr)];
        }
        const rows = <String, List<String>>{
          'Location': ['location', 'address', 'city'],
          'Phone': ['phone', 'phone_number'],
          'Transmission': ['transmission', 'transmissions'],
          'Courses available': ['courses_available', 'available_courses'],
          'Instructors': ['instructors_count', 'instructor_count'],
          'Vehicles': ['vehicles_count', 'vehicle_count'],
          'Rating': ['rating', 'average_rating'],
        };
        return [
          for (final school in schools)
            Card(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      learnerField(school, ['name', 'title']),
                      style: const TextStyle(fontSize: 20),
                    ),
                    if (sampleDataLabel(school).isNotEmpty)
                      Text(sampleDataLabel(school)),
                    if (_schoolPrice(school).isNotEmpty)
                      Text('${'Price'.tr}: ${_schoolPrice(school)}'),
                    for (final row in rows.entries)
                      if (learnerField(school, row.value).isNotEmpty)
                        Text(
                          '${row.key.tr}: ${learnerField(school, row.value)}',
                        ),
                    // Any other scalar fields the backend sends.
                    for (final entry in school.entries)
                      if (!rows.values.any(
                            (keys) => keys.contains(entry.key),
                          ) &&
                          ![
                            'id',
                            'name',
                            'title',
                            'practice',
                            'sample_data',
                            'sample_data_label',
                            'min_price',
                            'price',
                            'from_price',
                            'starting_price',
                            'price_npr',
                            'package_14_price_paisa',
                            'package_30_price_paisa',
                          ].contains(entry.key) &&
                          entry.value != null &&
                          entry.value is! Map &&
                          entry.value is! List)
                        Text('${entry.key}: ${entry.value}'),
                  ],
                ),
              ),
            ),
        ];
      },
    );
  }
}

/// List / Agenda toggle: agenda groups the same cards by Nepal date.
class AgendaList extends StatefulWidget {
  const AgendaList({
    super.key,
    required this.items,
    required this.dateOf,
    required this.cardOf,
  });
  final List<dynamic> items;
  final dynamic Function(dynamic item) dateOf;
  final Widget Function(dynamic item) cardOf;
  @override
  State<AgendaList> createState() => _AgendaListState();
}

class _AgendaListState extends State<AgendaList> {
  bool agenda = false;
  @override
  Widget build(BuildContext context) {
    final groups = agendaGroups(widget.items, widget.dateOf);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SegmentedButton<bool>(
          segments: [
            ButtonSegment(value: false, label: Text('List'.tr)),
            ButtonSegment(value: true, label: Text('Agenda'.tr)),
          ],
          selected: {agenda},
          onSelectionChanged: (v) => setState(() => agenda = v.first),
        ),
        const SizedBox(height: 12),
        if (!agenda)
          for (final item in widget.items) widget.cardOf(item)
        else
          for (final group in groups.entries) ...[
            Text(
              group.key.isEmpty ? 'Date to be confirmed'.tr : group.key,
              style: const TextStyle(fontSize: 18, fontWeight: FontWeight.bold),
            ),
            for (final item in group.value) widget.cardOf(item),
          ],
      ],
    );
  }
}

class LibrarySearchPage extends StatefulWidget {
  const LibrarySearchPage({super.key});
  @override
  State<LibrarySearchPage> createState() => _LibrarySearchPageState();
}

class _LibrarySearchPageState extends State<LibrarySearchPage> {
  final q = TextEditingController();
  bool busy = false;
  String? error;
  List<Map<String, dynamic>> results = const [];
  bool searched = false;

  @override
  void dispose() {
    q.dispose();
    super.dispose();
  }

  Future<void> search() async {
    if (busy || q.text.trim().isEmpty) return;
    setState(() {
      busy = true;
      error = null;
      searched = true;
    });
    try {
      final query = Uri(queryParameters: {'q': q.text.trim()}).query;
      final result = await LearnerApi.call('learner/library-search?$query');
      if (!mounted) return;
      setState(() {
        results = learnerItems(result, ['results', 'items', 'resources']);
        // Grouped payloads: {data: {traffic-sign: [...], notice: [...]}}
        if (results.isEmpty && result['data'] is Map) {
          results = [
            for (final entry
                in (result['data'] as Map<String, dynamic>).entries)
              if (entry.value is List)
                for (final item in entry.value as List)
                  if (item is Map)
                    {
                      ...Map<String, dynamic>.from(item),
                      'type': item['type'] ?? entry.key,
                    },
          ];
        }
      });
    } catch (e) {
      if (mounted) setState(() => error = e.toString());
    }
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('Search the library'.tr)),
    body: ListView(
      padding: const EdgeInsets.all(16),
      children: [
        TextField(
          controller: q,
          decoration: InputDecoration(
            labelText: 'Search'.tr,
            border: const OutlineInputBorder(),
            suffixIcon: IconButton(
              tooltip: 'Search'.tr,
              onPressed: busy ? null : search,
              icon: const Icon(Icons.search),
            ),
          ),
          onSubmitted: (_) => search(),
        ),
        if (busy) const Center(child: CircularProgressIndicator()),
        if (error != null) Text(error!.tr),
        if (searched && !busy && error == null && results.isEmpty)
          Text('No resources match this selection.'.tr),
        for (final item in results)
          Card(
            child: ListTile(
              title: Text(learnerField(item, ['title', 'name'])),
              subtitle: Text(
                [
                  learnerField(item, ['type', 'category']),
                  learnerField(item, ['location']),
                  if (item['publish_at'] != null)
                    '${'Published'.tr}: ${originalDateLabel(item['publish_at'])}',
                  learnerField(item, ['language']),
                ].where((s) => s.isNotEmpty).join('\n'),
              ),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Get.to(() => ResourcePage(resource: item)),
            ),
          ),
      ],
    ),
  );
}

/// Local cache for the offline pack. GetStorage is already a
/// dependency; an in-memory copy keeps the quiz usable even if
/// storage is unavailable (web/tests).
class OfflinePackStore {
  static const key = 'offline_pack_v1';
  static Map<String, dynamic>? _memory;

  static void save(Map<String, dynamic> pack) {
    _memory = pack;
    try {
      GetStorage().write(key, jsonEncode(pack));
    } catch (_) {
      // In-memory copy still serves this session.
    }
  }

  static Map<String, dynamic>? read() {
    if (_memory != null) return _memory;
    try {
      final raw = GetStorage().read(key);
      if (raw is String && raw.isNotEmpty) {
        final decoded = jsonDecode(raw);
        if (decoded is Map) {
          return _memory = Map<String, dynamic>.from(decoded);
        }
      }
    } catch (_) {}
    return null;
  }

  static void clearMemoryForTest() => _memory = null;
}

List<Map<String, dynamic>> offlineQuestions(Map<String, dynamic>? pack) {
  if (pack == null) return const [];
  final direct = learnerItems(pack, ['questions', 'quiz_questions']);
  if (direct.isNotEmpty) return direct;
  final data = pack['data'];
  if (data is Map) {
    for (final key in ['quiz', 'practice', 'mock']) {
      final section = data[key];
      if (section is Map) {
        final nested = learnerItems(Map<String, dynamic>.from(section), [
          'questions',
          'items',
        ]);
        if (nested.isNotEmpty) return nested;
      }
      if (section is List) {
        return learnerItems({'data': section}, ['questions']);
      }
    }
    final items = learnerItems(pack, ['items', 'resources']);
    return items
        .where(
          (i) =>
              i['options'] != null || '${i['type'] ?? ''}'.contains('question'),
        )
        .toList();
  }
  return const [];
}

int offlineCount(Map<String, dynamic>? pack, List<String> keys) {
  if (pack == null) return 0;
  final items = learnerItems(pack, keys);
  if (items.isNotEmpty) return items.length;
  final data = pack['data'];
  if (data is Map) {
    for (final key in keys) {
      final value = data[key];
      if (value is num) return value.toInt();
      if (value is Map && value['count'] is num) {
        return (value['count'] as num).toInt();
      }
    }
  }
  return 0;
}

class OfflinePackPage extends StatefulWidget {
  const OfflinePackPage({super.key});
  @override
  State<OfflinePackPage> createState() => _OfflinePackPageState();
}

class _OfflinePackPageState extends State<OfflinePackPage> {
  bool busy = false;
  String? error;
  Map<String, dynamic>? pack;

  @override
  void initState() {
    super.initState();
    pack = OfflinePackStore.read();
  }

  Future<void> download() async {
    if (busy) return;
    setState(() {
      busy = true;
      error = null;
    });
    try {
      final result = await LearnerApi.call('learner/offline-pack');
      final saved = {
        ...result,
        'downloaded_at': DateTime.now().toUtc().toIso8601String(),
      };
      OfflinePackStore.save(saved);
      if (mounted) setState(() => pack = saved);
    } catch (e) {
      if (mounted) setState(() => error = e.toString());
    }
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) {
    final questions = offlineQuestions(pack);
    return Scaffold(
      appBar: AppBar(title: Text('Offline pack'.tr)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(
            'Download study material once, then practise without internet.'.tr,
          ),
          if (pack?['downloaded_at'] != null)
            Text(
              '${'Downloaded'.tr}: ${nepalTimeLabel(pack!['downloaded_at'])}',
            ),
          if (pack != null) ...[
            Text('${'Questions'.tr}: ${questions.length}'),
            Text(
              '${'Traffic signs'.tr}: ${offlineCount(pack, ['signs', 'traffic_signs', 'traffic-sign'])}',
            ),
            Text(
              '${'Notices'.tr}: ${offlineCount(pack, ['notices', 'notice'])}',
            ),
          ],
          if (error != null) Text(error!.tr),
          ElevatedButton(
            onPressed: busy ? null : download,
            child: Text(
              (pack == null ? 'Download offline pack' : 'Update offline pack')
                  .tr,
            ),
          ),
          if (busy) const Center(child: CircularProgressIndicator()),
          ElevatedButton(
            onPressed: questions.isEmpty
                ? null
                : () => Get.to(() => OfflineQuizPage(questions: questions)),
            child: Text('Open offline quiz'.tr),
          ),
          if (pack != null && questions.isEmpty)
            Text('This pack has no quiz questions yet.'.tr),
        ],
      ),
    );
  }
}

class OfflineQuizPage extends StatefulWidget {
  const OfflineQuizPage({super.key, required this.questions});
  final List<Map<String, dynamic>> questions;
  @override
  State<OfflineQuizPage> createState() => _OfflineQuizPageState();
}

class _OfflineQuizPageState extends State<OfflineQuizPage> {
  int index = 0;
  int score = 0;
  String? selected;
  bool checked = false;

  Map<String, String> optionsOf(Map<String, dynamic> q) {
    final raw = q['options'] ?? q['choices'] ?? q['answers'];
    if (raw is Map) {
      return {for (final e in raw.entries) '${e.key}': '${e.value}'};
    }
    if (raw is List) {
      return {
        for (var i = 0; i < raw.length; i++)
          String.fromCharCode(65 + i): raw[i] is Map
              ? learnerField(Map<String, dynamic>.from(raw[i]), [
                  'text',
                  'label',
                  'title',
                ])
              : '${raw[i]}',
      };
    }
    return const {};
  }

  String correctOf(Map<String, dynamic> q, Map<String, String> options) {
    final raw = learnerField(q, [
      'correct',
      'correct_answer',
      'answer',
      'correct_option',
    ]);
    if (options.containsKey(raw)) return raw;
    // Answer may be the full option text instead of its letter.
    for (final entry in options.entries) {
      if (entry.value == raw) return entry.key;
    }
    return raw;
  }

  @override
  Widget build(BuildContext context) {
    if (widget.questions.isEmpty || index >= widget.questions.length) {
      return Scaffold(
        appBar: AppBar(title: Text('Offline quiz'.tr)),
        body: Center(
          child: Text(
            widget.questions.isEmpty
                ? 'This pack has no quiz questions yet.'.tr
                : '${'Result'.tr}: $score / ${widget.questions.length}',
            style: const TextStyle(fontSize: 22),
          ),
        ),
      );
    }
    final q = widget.questions[index];
    final options = optionsOf(q);
    final correct = correctOf(q, options);
    return Scaffold(
      appBar: AppBar(
        title: Text(
          '${'Offline quiz'.tr} ${index + 1}/${widget.questions.length}',
        ),
      ),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          learnerImage(q['image_url'] ?? q['media_url']),
          Text(
            learnerField(q, ['text', 'question', 'title']),
            style: Theme.of(context).textTheme.titleLarge,
          ),
          RadioGroup<String>(
            groupValue: selected,
            onChanged: (v) {
              if (!checked) setState(() => selected = v);
            },
            child: Column(
              children: [
                for (final option in options.entries)
                  RadioListTile<String>(
                    value: option.key,
                    title: Text('${option.key}. ${option.value}'),
                    enabled: !checked,
                  ),
              ],
            ),
          ),
          if (!checked)
            ElevatedButton(
              onPressed: selected == null
                  ? null
                  : () => setState(() {
                      checked = true;
                      if (selected == correct) score++;
                    }),
              child: Text('Check answer'.tr),
            )
          else ...[
            Text(
              selected == correct
                  ? 'Correct.'.tr
                  : '${'Correct answer'.tr}: $correct',
            ),
            if (learnerField(q, ['explanation']).isNotEmpty)
              Text(learnerField(q, ['explanation'])),
            ElevatedButton(
              onPressed: () => setState(() {
                index++;
                selected = null;
                checked = false;
              }),
              child: Text('Next'.tr),
            ),
          ],
        ],
      ),
    );
  }
}
