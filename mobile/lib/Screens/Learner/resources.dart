import 'package:learn_to_drive/Services/session.dart';
import 'package:learn_to_drive/Screens/AuthScreen/login.dart';
import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'dart:convert';

import 'package:get_storage/get_storage.dart';
import 'package:learn_to_drive/Services/learner_api.dart';
import 'package:learn_to_drive/Services/safe_links.dart';
import 'package:learn_to_drive/utils/pdf_reader.dart';
import 'common.dart';


/// Local spaced repetition for flashcards (GetStorage is already a
/// dependency; no shared_preferences needed). Known cards come back
/// after 1, 3, 7, 14 then 30 days; still-learning cards tomorrow.
class FlashcardProgress {
  static const storageKey = 'flashcard_progress_v1';
  static Map<String, dynamic> _memory = {};
  static bool _loaded = false;
  static String keyOf(dynamic card) => '${card['id'] ?? card['title'] ?? ''}';
  static Map<String, dynamic> all() {
    if (!_loaded) {
      _loaded = true;
      try {
        final raw = GetStorage().read(storageKey);
        final decoded = raw is String ? jsonDecode(raw) : raw;
        if (decoded is Map) _memory = Map<String, dynamic>.from(decoded);
      } catch (_) {}
    }
    return _memory;
  }
  static Map<String, dynamic>? of(dynamic card) {
    final value = all()[keyOf(card)];
    return value is Map ? Map<String, dynamic>.from(value) : null;
  }
  static bool isDue(dynamic card) {
    final progress = of(card);
    if (progress == null) return true;
    final due = DateTime.tryParse('${progress['due_at'] ?? ''}');
    return due == null || !due.isAfter(DateTime.now());
  }
  static void mark(dynamic card, {required bool known}) {
    final previous = of(card);
    final reps = known ? ((previous?['reps'] as num?)?.toInt() ?? 0) + 1 : 0;
    const intervals = [1, 3, 7, 14, 30];
    final days = known ? intervals[reps - 1 > 4 ? 4 : reps - 1] : 1;
    all()[keyOf(card)] = {
      'status': known ? 'known' : 'learning',
      'reps': reps,
      'interval_days': days,
      'due_at': DateTime.now().add(Duration(days: days)).toIso8601String(),
    };
    try { GetStorage().write(storageKey, jsonEncode(_memory)); } catch (_) {}
  }
  static int count(String status) =>
      all().values.where((v) => v is Map && v['status'] == status).length;
}

class FlashcardsPage extends StatefulWidget {
  const FlashcardsPage({super.key});
  @override
  State<FlashcardsPage> createState() => _FlashcardsPageState();
}

class _FlashcardsPageState extends State<FlashcardsPage> {
  final List<dynamic> cards = [];
  int index = 0;
  int? page = 1;
  bool busy = false, revealed = false;
  String? error;
  @override
  void initState() {
    super.initState();
    load();
  }

  Future<void> load() async {
    if (busy || page == null) return;
    setState(() {
      busy = true;
      error = null;
    });
    try {
      final r = await LearnerApi.call(
          'learner/library/traffic-sign?flashcards=1&page=$page');
      if (!mounted) return;
      setState(() {
        final fresh = learnerItems(r, ['items', 'cards']);
        // Due / still-learning cards first, keeping server order otherwise.
        cards.addAll([
          ...fresh.where(FlashcardProgress.isDue),
          ...fresh.where((c) => !FlashcardProgress.isDue(c)),
        ]);
        page = r['next_page'] is int ? r['next_page'] : null;
      });
    } catch (e) {
      if (mounted) setState(() => error = e.toString());
    }
    if (mounted) setState(() => busy = false);
  }

  Future<void> advance() async {
    if (index + 1 == cards.length) await load();
    if (mounted && index + 1 < cards.length) {
      setState(() { index++; revealed = false; });
    } else if (mounted) {
      setState(() => revealed = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text('Traffic sign flashcards'.tr)),
        body: ListView(padding: const EdgeInsets.all(20), children: [
          Text('${FlashcardProgress.count('known')} ${'known'.tr} · ${FlashcardProgress.count('learning')} ${'still learning'.tr}'),
          if (cards.isNotEmpty) ...[
            Text('${index + 1} / ${cards.length}'),
            learnerImage(cards[index]['media_url']),
            ElevatedButton(
                onPressed: () => setState(() => revealed = !revealed),
                child: Text((revealed ? 'Hide answer' : 'Reveal answer').tr)),
            if (revealed) ...[
              Text(cards[index]['title']),
              Text(cards[index]['description'] ?? ''),
              if (FlashcardProgress.of(cards[index]) != null)
                Text('${FlashcardProgress.of(cards[index])!['status'].toString().tr} · ${'next review in'.tr} ${FlashcardProgress.of(cards[index])!['interval_days']} ${'days'.tr}'),
              Wrap(spacing: 12, children: [
                ElevatedButton(
                    onPressed: busy ? null : () async {
                      FlashcardProgress.mark(cards[index], known: false);
                      await advance();
                    },
                    child: Text('Still learning'.tr)),
                ElevatedButton(
                    onPressed: busy ? null : () async {
                      FlashcardProgress.mark(cards[index], known: true);
                      await advance();
                    },
                    child: Text('Known'.tr)),
              ]),
            ],
            Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
              TextButton(
                  onPressed: index == 0
                      ? null
                      : () => setState(() {
                            index--;
                            revealed = false;
                          }),
                  child: Text('Previous'.tr)),
              TextButton(
                  onPressed: busy || (index + 1 == cards.length && page == null)
                      ? null
                      : advance,
                  child: Text('Next'.tr)),
            ]),
          ],
          if (busy) const Center(child: CircularProgressIndicator()),
          if (error != null)
            TextButton(onPressed: load, child: Text('Retry'.tr)),
          if (!busy && error == null && cards.isEmpty)
            Text('No resources match this selection.'.tr),
        ]),
      );
}

class ResourceListPage extends StatefulWidget {
  const ResourceListPage(
      {super.key, required this.type, required this.title, this.saved = false});
  final String type, title;
  final bool saved;
  @override
  State<ResourceListPage> createState() => _ResourceListPageState();
}

class _ResourceListPageState extends State<ResourceListPage> {
  final search = TextEditingController();
  final location = TextEditingController();
  String language = '';
  String category = '';
  final Set<String> categories = {};
  final List<dynamic> items = [];
  int? page = 1;
  bool busy = false;
  String? error;
  @override
  void initState() {
    super.initState();
    load();
  }

  @override
  void dispose() {
    search.dispose();
    location.dispose();
    super.dispose();
  }

  bool get isNotice => widget.type.contains('notice');
  bool get isSign => widget.type.contains('traffic-sign');
  String categoryOf(dynamic item) => learnerField(
      item is Map ? item : const {},
      ['category', 'sign_category', 'group', 'notice_category']);

  Future<void> load({bool reset = false}) async {
    if (busy) return;
    if (reset) {
      items.clear();
      page = 1;
    }
    if (page == null) return;
    setState(() {
      busy = true;
      error = null;
    });
    try {
      final query = Uri(queryParameters: {
        'page': '$page',
        'q': search.text,
        'language': language,
        if (category.isNotEmpty) 'category': category,
        if (isNotice && location.text.trim().isNotEmpty)
          'location': location.text.trim(),
      }).query;
      final result = await LearnerApi.call(widget.saved
          ? 'learner/saved?page=$page'
          : 'learner/library/${widget.type}?$query');
      if (!mounted) return;
      setState(() {
        final fresh = learnerItems(result, ['items', 'resources', 'notices']);
        items.addAll(fresh);
        page = result['next_page'] is int ? result['next_page'] : null;
        final facets = result['categories'] ??
            (result['facets'] is Map ? result['facets']['categories'] : null);
        if (facets is List) {
          categories.addAll(facets.map((c) =>
              c is Map ? learnerField(c, ['name', 'title', 'value']) : '$c'));
        }
        categories.addAll(fresh.map(categoryOf).where((c) => c.isNotEmpty));
        categories.remove('');
      });
    } catch (e) {
      if (mounted) setState(() => error = e.toString());
    }
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
      appBar: AppBar(title: Text(widget.title.tr)),
      body: ListView(padding: const EdgeInsets.all(16), children: [
        if (!widget.saved)
          TextField(
              controller: search,
              decoration: InputDecoration(
                  labelText: 'Search'.tr,
                  suffixIcon: IconButton(
                      tooltip: 'Search'.tr,
                      onPressed: () => load(reset: true),
                      icon: const Icon(Icons.search))),
              onSubmitted: (_) => load(reset: true)),
        if (!widget.saved && (isSign || isNotice || categories.isNotEmpty))
          DropdownButton<String>(
              value: category,
              isExpanded: true,
              items: ['', ...categories]
                  .map((v) => DropdownMenuItem(
                      value: v,
                      child: Text((v.isEmpty ? 'All categories' : v).tr)))
                  .toList(),
              onChanged: busy ? null : (v) {
                      setState(() => category = v ?? '');
                      load(reset: true);
                    }),
        if (!widget.saved && isNotice)
          TextField(
              controller: location,
              decoration: InputDecoration(
                  labelText: 'Location'.tr,
                  suffixIcon: IconButton(
                      tooltip: 'Search'.tr,
                      onPressed: () => load(reset: true),
                      icon: const Icon(Icons.search))),
              onSubmitted: (_) => load(reset: true)),
        if (['question-bank', 'exam-information'].contains(widget.type))
          DropdownButton<String>(
              value: language,
              isExpanded: true,
              items: ['', 'English', 'Nepali']
                  .map((v) => DropdownMenuItem(
                      value: v,
                      child: Text((v.isEmpty ? 'All languages' : v).tr)))
                  .toList(),
              onChanged: busy
                  ? null
                  : (v) {
                      setState(() => language = v!);
                      load(reset: true);
                    }),
        for (final entry in items)
          if ((category.isEmpty ||
                  categoryOf(widget.saved ? entry['resource'] : entry).isEmpty ||
                  categoryOf(widget.saved ? entry['resource'] : entry) == category) &&
              (!isNotice ||
                  location.text.trim().isEmpty ||
                  learnerField((widget.saved ? entry['resource'] : entry) ?? const {},
                          ['location', 'office', 'district']).isEmpty ||
                  learnerField((widget.saved ? entry['resource'] : entry) ?? const {},
                          ['location', 'office', 'district'])
                      .toLowerCase()
                      .contains(location.text.trim().toLowerCase())))
          Builder(builder: (context) {
            final item = widget.saved ? entry['resource'] : entry;
            return Card(
                child: ListTile(
                    title: Text(item?['title']?.toString() ??
                        'Resource unavailable'.tr),
                    subtitle: Text([
                      item?['language'] ?? '',
                      categoryOf(item),
                      learnerField(item ?? const {}, ['location', 'office', 'district']),
                      if (item?['publish_at'] != null)
                        '${'Published'.tr}: ${originalDateLabel(item['publish_at'])}',
                    ].where((line) => '$line'.isNotEmpty).join('\n')),
                    onTap: item == null
                        ? null
                        : () async {
                            await Get.to(() => ResourcePage(
                                resource: Map<String, dynamic>.from(item)));
                            if (mounted) await load(reset: true);
                          },
                    trailing: widget.saved
                        ? IconButton(
                            icon: const Icon(Icons.bookmark_remove),
                            tooltip: 'Remove from saved'.tr,
                            onPressed: () => learnerAction(() async {
                                  await LearnerApi.call(
                                      'learner/saved/${entry['bookmark_id']}',
                                      method: 'DELETE');
                                  await load(reset: true);
                                }))
                        : const Icon(Icons.chevron_right)));
          }),
        if (error != null) Text(error!),
        if (busy) const Center(child: CircularProgressIndicator()),
        if (!busy && items.isEmpty)
          Text('No resources match this selection.'.tr),
        if (!busy && page != null)
          TextButton(
              onPressed: load,
              child: Text((error == null ? 'Load more' : 'Retry').tr)),
      ]));
}

class ResourcePage extends StatefulWidget {
  const ResourcePage({super.key, required this.resource});
  final Map<String, dynamic> resource;
  @override
  State<ResourcePage> createState() => _ResourcePageState();
}

class _ResourcePageState extends State<ResourcePage> {
  bool revealed = false, saving = false;
  int? bookmarkId;
  @override
  void initState() {
    super.initState();
    bookmarkId = widget.resource['bookmark_id'];
  }

  @override
  Widget build(BuildContext context) {
    final r = widget.resource;
    final type = r['type'];
    final reveal = ['traffic-sign', 'vision-test'].contains(type);
    final media = r['media_url']?.toString() ?? '';
    return Scaffold(
        appBar: AppBar(
            title: Text(
                (reveal ? 'Look, think, reveal' : r['title']).toString().tr)),
        body: ListView(padding: const EdgeInsets.all(20), children: [
          if (reveal && SafeLinks.parse(media, media: true) != null)
            Image.network(media,
                height: 250,
                fit: BoxFit.contain,
                errorBuilder: (_, __, ___) => Text('Image unavailable'.tr)),
          if (reveal)
            ElevatedButton(
                onPressed: () => setState(() => revealed = !revealed),
                child: Text((revealed ? 'Hide answer' : 'Reveal answer').tr)),
          if (!reveal || revealed) ...[
            Text(r['title'] ?? '',
                style: Theme.of(context).textTheme.headlineSmall),
            if (learnerField(r, ['category', 'sign_category', 'group']).isNotEmpty)
              Text('${'Category'.tr}: ${learnerField(r, ['category', 'sign_category', 'group'])}'),
            if (learnerField(r, ['location', 'office', 'district']).isNotEmpty)
              Text('${'Location'.tr}: ${learnerField(r, ['location', 'office', 'district'])}'),
            if (r['publish_at'] != null)
              Text('${'Published'.tr}: ${originalDateLabel(r['publish_at'])}'),
            const SizedBox(height: 16),
            Text(r['description'] ?? '')
          ],
          if (type == 'vision-test')
            Padding(
                padding: const EdgeInsets.all(12),
                child: Text(
                    'This is a learning exercise, not a medical assessment.'
                        .tr)),
          if (['question-bank', 'exam-information'].contains(type) &&
              media.isNotEmpty)
            ElevatedButton(
                onPressed: () => Get.to(
                    () => PdfReaderScreen(title: r['title'], url: media)),
                child: Text('Open PDF'.tr)),
          if (r['external_url'] != null)
            TextButton(
                onPressed: () => SafeLinks.open(r['external_url']),
                child: Text('Open source'.tr)),
          if (!Session.isAuthenticated)
            TextButton(
                onPressed: () => Get.to(() => const LoginScreen()),
                child: Text('Sign in to save resources'.tr)),
          if (Session.isAuthenticated)
            TextButton.icon(
                icon: Icon(bookmarkId == null
                    ? Icons.bookmark_add
                    : Icons.bookmark_remove),
                label: Text(
                    (bookmarkId == null ? 'Save resource' : 'Remove from saved')
                        .tr),
                onPressed: saving
                    ? null
                    : () async {
                        setState(() => saving = true);
                        await learnerAction(() async {
                          if (bookmarkId == null) {
                            final result = await LearnerApi.call(
                                'learner/saved/$type/${r['id']}',
                                method: 'POST');
                            if (mounted) {
                              setState(() =>
                                  bookmarkId = result['data']['bookmark_id']);
                            }
                          } else {
                            await LearnerApi.call('learner/saved/$bookmarkId',
                                method: 'DELETE');
                            if (mounted) setState(() => bookmarkId = null);
                          }
                        });
                        if (mounted) setState(() => saving = false);
                      }),
          if (Session.isAuthenticated)
            TextButton.icon(
                icon: const Icon(Icons.flag_outlined),
                label: Text('Report a problem'.tr),
                onPressed: () => Get.to(() => LearnerFormPage(
                    title: 'Report a problem',
                    path: 'content/$type/${r['id']}/report',
                    fields: const {'message': 'Describe the problem'}))),
        ]));
  }
}
