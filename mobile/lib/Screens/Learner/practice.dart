import 'dart:async';
import 'package:get_storage/get_storage.dart';
import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:learn_to_drive/Services/learner_api.dart';
import 'common.dart';
import 'parity.dart';
import 'resources.dart';

class PracticeSetupPage extends StatefulWidget {
  const PracticeSetupPage({
    super.key,
    this.personalized = false,
    this.mock = false,
    this.revision = false,
    this.topic = '',
  });
  final bool personalized, mock, revision;
  final String topic;
  @override
  State<PracticeSetupPage> createState() => _PracticeSetupPageState();
}

class _PracticeSetupPageState extends State<PracticeSetupPage> {
  int count = 5;
  String category = '', language = Get.locale?.languageCode ?? 'en';
  bool busy = false;
  @override
  void initState() {
    super.initState();
    final saved = GetStorage().read('practice_language');
    if (saved == 'en' || saved == 'ne') language = saved;
    category = widget.topic;
    if (widget.mock) count = 25;
  }

  @override
  Widget build(BuildContext context) => LearnerDataPage(
    title: widget.mock
        ? '30-minute mock exam'
        : (widget.personalized ? 'Personalized practice' : 'Practice'),
    path: 'learner/catalog',
    builder: (result, refresh) => [
      Text(
        'Set up your session'.tr,
        style: Theme.of(context).textTheme.headlineSmall,
      ),
      Card(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text('Practice modes'.tr, style: const TextStyle(fontSize: 18)),
              Text(
                '${'Regular'.tr}: ${'choose 5, 10 or 20 questions and review each answer.'.tr}',
              ),
              Text(
                '${'Mock'.tr}: ${'25 questions in 30 minutes. Score at least 60% (15 of 25) to pass. This is a study mock, not the official exam. Mobile mock mixes both licence categories with app-written general questions; use the website to choose Category A/K or B only.'.tr}',
              ),
              Text(
                '${'Flashcards'.tr}: ${'reveal each traffic sign, then mark it Known or Still learning. Cards return for review over time.'.tr}',
              ),
            ],
          ),
        ),
      ),
      DropdownButtonFormField<int>(
        initialValue: count,
        decoration: InputDecoration(labelText: 'Questions'.tr),
        items: (widget.mock ? [25] : [5, 10, 20])
            .map((v) => DropdownMenuItem(value: v, child: Text('$v')))
            .toList(),
        onChanged: (v) => setState(() => count = v!),
      ),
      DropdownButtonFormField<String>(
        initialValue: language,
        decoration: InputDecoration(labelText: 'Question language'.tr),
        items: const [
          DropdownMenuItem(value: 'en', child: Text('English')),
          DropdownMenuItem(value: 'ne', child: Text('नेपाली')),
        ],
        onChanged: (v) {
          setState(() => language = v!);
          GetStorage().write('practice_language', v);
        },
      ),
      DropdownButtonFormField<String>(
        initialValue: category,
        decoration: InputDecoration(labelText: 'Topic'.tr),
        items: [
          DropdownMenuItem(value: '', child: Text('All topics'.tr)),
          for (final v in result['data']['categories'])
            DropdownMenuItem(value: v.toString(), child: Text(v.toString())),
        ],
        onChanged: (v) => setState(() => category = v!),
      ),
      ElevatedButton(
        onPressed: busy
            ? null
            : () async {
                setState(() => busy = true);
                await learnerAction(() async {
                  final r = await LearnerApi.call(
                    'learner/practice',
                    method: 'POST',
                    data: {
                      'count': count,
                      'category': category,
                      'language': language,
                      if (widget.personalized) 'mode': 'personalized',
                      if (widget.mock) 'mode': 'mock',
                      if (widget.revision) 'mode': 'revision',
                    },
                  );
                  await Get.to(() => PracticeAttemptPage(id: r['data']['id']));
                });
                if (mounted) setState(() => busy = false);
              },
        child: Text('Start practice'.tr),
      ),
      if (!widget.mock)
        learnerTile(
          '30-minute mock exam',
          () => Get.to(() => const PracticeSetupPage(mock: true)),
        ),
      learnerTile(
        'Traffic sign flashcards',
        () => Get.to(() => const FlashcardsPage()),
      ),
      learnerTile('Offline pack', () => Get.to(() => const OfflinePackPage())),
      learnerTile(
        'Vision practice',
        () => Get.to(
          () => const ResourceListPage(
            type: 'vision-test',
            title: 'Vision practice',
          ),
        ),
      ),
    ],
  );
}

class PracticeAttemptPage extends StatefulWidget {
  const PracticeAttemptPage({super.key, required this.id});
  final int id;
  @override
  State<PracticeAttemptPage> createState() => _PracticeAttemptPageState();
}

class _PracticeAttemptPageState extends State<PracticeAttemptPage>
    with WidgetsBindingObserver {
  Map<String, dynamic>? attempt;
  Map<String, dynamic> answers = {};
  String? error;
  String status = '';
  bool busy = false, dirty = false, finalizationRequested = false;
  Duration serverOffset = Duration.zero;
  Timer? timer, autosave;
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    load();
    timer = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted) {
        setState(() {});
        if (attempt?['mode'] == 'mock' &&
            attempt?['completed_at'] == null &&
            DateTime.parse(
              attempt!['expires_at'],
            ).isBefore(DateTime.now().add(serverOffset)) &&
            !busy &&
            !finalizationRequested) {
          busy = true;
          finalizationRequested = true;
          load().whenComplete(() {
            if (mounted) setState(() => busy = false);
          });
        }
      }
    });
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    timer?.cancel();
    autosave?.cancel();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && !dirty && !busy) load();
  }

  Future<void> load() async {
    try {
      final r = await LearnerApi.call('learner/practice/${widget.id}');
      if (mounted) {
        setState(() {
          attempt = r['data'];
          if (attempt!['server_time'] != null) {
            serverOffset = DateTime.parse(
              attempt!['server_time'],
            ).difference(DateTime.now());
          }
          answers = Map<String, dynamic>.from(attempt!['answers']);
          error = null;
          if (attempt!['completed_at'] != null) dirty = false;
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          error = e.toString();
          status = e.toString();
        });
      }
    }
  }

  Future<void> save({bool submit = false}) async {
    if (busy) return;
    setState(() => busy = true);
    final sent = Map<String, dynamic>.from(answers);
    try {
      final r = await LearnerApi.call(
        'learner/practice/${widget.id}',
        method: submit ? 'POST' : 'PATCH',
        data: {'answers': sent},
      );
      if (!mounted) return;
      setState(() {
        dirty = false;
        status = 'Answers saved.';
        if (submit) attempt = r['data'];
      });
    } catch (e) {
      if (mounted) setState(() => status = e.toString());
    }
    if (mounted) setState(() => busy = false);
  }

  @override
  Widget build(BuildContext context) {
    if (attempt == null) {
      return Scaffold(
        appBar: AppBar(title: Text('Practice'.tr)),
        body: Center(
          child: error == null
              ? const CircularProgressIndicator()
              : TextButton(onPressed: load, child: Text(error!)),
        ),
      );
    }
    final completed = attempt!['completed_at'] != null;
    final remaining = DateTime.parse(
      attempt!['expires_at'],
    ).difference(DateTime.now().add(serverOffset));
    final mockTotal = (attempt!['questions'] as List).length;
    final mockScore = (attempt!['score'] as num?)?.toInt() ?? 0;
    final mockNeeded = (mockTotal * 0.6).ceil();
    final mockPercent = mockTotal == 0
        ? 0
        : (mockScore / mockTotal * 100).round();
    return PopScope(
      canPop: !dirty && !busy,
      onPopInvokedWithResult: (didPop, result) async {
        if (didPop || busy) return;
        if (dirty) {
          await save();
        }
        if (!context.mounted) return;
        if (!dirty) {
          Navigator.pop(context);
          return;
        }
        final leave =
            await showDialog<bool>(
              context: context,
              builder: (context) => AlertDialog(
                title: Text('Leave without saving?'.tr),
                actions: [
                  TextButton(
                    onPressed: () => Navigator.pop(context, false),
                    child: Text('Cancel'.tr),
                  ),
                  TextButton(
                    onPressed: () => Navigator.pop(context, true),
                    child: Text('Leave'.tr),
                  ),
                ],
              ),
            ) ??
            false;
        if (leave && context.mounted) {
          setState(() => dirty = false);
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (context.mounted) Navigator.pop(context);
          });
        }
      },
      child: Scaffold(
        appBar: AppBar(
          actions: [
            IconButton(
              icon: const Icon(Icons.open_in_browser),
              tooltip: 'Continue on website'.tr,
              onPressed: busy
                  ? null
                  : () async {
                      autosave?.cancel();
                      if (dirty) await save();
                      if (mounted && !dirty && !busy) {
                        await website('practice.attempt', attemptId: widget.id);
                      }
                    },
            ),
          ],
          title: Text(
            completed
                ? '${attempt!['score']} / ${(attempt!['questions'] as List).length}'
                : '${remaining.isNegative ? 0 : remaining.inMinutes}:${(remaining.inSeconds % 60).abs().toString().padLeft(2, '0')}',
          ),
        ),
        body: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (completed && attempt!['mode'] == 'mock' && mockTotal > 0)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Text(
                    (mockScore >= mockNeeded
                            ? 'Mock result: Pass. You scored :score of :total (:percent%). The pass mark is 60% (:needed of :total). This is a study mock, not an official result.'
                            : 'Mock result: Not yet. You scored :score of :total (:percent%). The pass mark is 60% (:needed of :total). This is a study mock, not an official result.')
                        .trParams({
                          'score': '$mockScore',
                          'total': '$mockTotal',
                          'percent': '$mockPercent',
                          'needed': '$mockNeeded',
                        }),
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                ),
              ),
            if (!completed && remaining.isNegative)
              Text('This session has expired. Start a new session.'.tr),
            if (!completed &&
                remaining.isNegative &&
                attempt!['mode'] == 'mock')
              TextButton(
                onPressed: busy ? null : load,
                child: Text('Check results'.tr),
              ),
            for (final q in attempt!['questions'])
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      learnerImage(q['image_url'], semanticLabel: q['image_alt']),
                      Text(
                        q['text'],
                        style: Theme.of(context).textTheme.titleLarge,
                      ),
                      RadioGroup<String>(
                        groupValue: answers['${q['id']}'],
                        onChanged: (v) {
                          if (completed || remaining.isNegative || busy) return;
                          setState(() {
                            answers['${q['id']}'] = v;
                            dirty = true;
                            status = 'Unsaved changes';
                          });
                          autosave?.cancel();
                          autosave = Timer(
                            const Duration(milliseconds: 700),
                            save,
                          );
                        },
                        child: Column(
                          children: [
                            for (final option in (q['options'] as Map).entries)
                              RadioListTile<String>(
                                value: option.key,
                                title: Text('${option.key}. ${option.value}'),
                                enabled:
                                    !completed &&
                                    !remaining.isNegative &&
                                    !busy,
                              ),
                          ],
                        ),
                      ),
                      if (completed) ...[
                        Text('${'Correct answer'.tr}: ${q['correct']}'),
                        Text(q['explanation'] ?? ''),
                      ],
                      TextButton(
                        onPressed: () => Get.to(
                          () => LearnerFormPage(
                            title: 'Report a problem',
                            path: 'content/question/${q['id']}/report',
                            fields: const {'message': 'Describe the problem'},
                          ),
                        ),
                        child: Text('Report a problem'.tr),
                      ),
                    ],
                  ),
                ),
              ),
            if (status.isNotEmpty)
              Semantics(liveRegion: true, child: Text(status.tr)),
            if (!completed && !remaining.isNegative) ...[
              OutlinedButton(
                onPressed: busy
                    ? null
                    : () async {
                        await save();
                        if (mounted && !dirty) Get.back();
                      },
                child: Text('Save and continue later'.tr),
              ),
              ElevatedButton(
                onPressed: busy ? null : () => save(submit: true),
                child: Text('Submit answers'.tr),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
