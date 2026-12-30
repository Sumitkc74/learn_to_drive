import 'package:get_storage/get_storage.dart';
import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:learn_to_drive/Services/learner_api.dart';
import 'package:learn_to_drive/Services/safe_links.dart';
import 'demo_role_bar.dart';

Widget learnerImage(dynamic url, {dynamic semanticLabel}) {
  if (url is! String || SafeLinks.parse(url, media: true) == null) {
    return const SizedBox.shrink();
  }
  return Image.network(
    url,
    height: 220,
    fit: BoxFit.contain,
    semanticLabel: semanticLabel is String && semanticLabel.isNotEmpty
        ? semanticLabel
        : null,
    errorBuilder: (_, __, ___) => Text('Image unavailable'.tr),
  );
}

Future<void> learnerAction(Future<void> Function() action) async {
  try {
    await action();
  } catch (error) {
    Get.snackbar(
      'Unable to continue'.tr,
      error is LearnerApiError ? error.message.tr : 'Please try again.'.tr,
    );
  }
}

class LearnerDataPage extends StatefulWidget {
  const LearnerDataPage({
    super.key,
    required this.title,
    required this.path,
    required this.builder,
    this.actions,
  });
  final String title, path;
  final List<Widget> Function(Map<String, dynamic>, VoidCallback) builder;
  final List<Widget>? actions;
  @override
  State<LearnerDataPage> createState() => _LearnerDataPageState();
}

class _LearnerDataPageState extends State<LearnerDataPage>
    with WidgetsBindingObserver {
  late Future<Map<String, dynamic>> result;
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    refresh();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && mounted) refresh();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  void refresh() {
    setState(() {
      result = LearnerApi.call(widget.path);
    });
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(widget.title.tr),
      actions: [
        IconButton(
          onPressed: refresh,
          icon: const Icon(Icons.refresh),
          tooltip: 'Refresh'.tr,
        ),
        ...?widget.actions,
      ],
    ),
    body: Column(
      children: [
        // Demo role-switch bar; empty for real accounts/guests.
        connectedDemoRoleBar(),
        Expanded(
          child: FutureBuilder<Map<String, dynamic>>(
            future: result,
            builder: (context, snapshot) {
              if (snapshot.hasError) {
                return SingleChildScrollView(
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Center(
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(snapshot.error.toString().tr),
                          TextButton(
                            onPressed: refresh,
                            child: Text('Retry'.tr),
                          ),
                        ],
                      ),
                    ),
                  ),
                );
              }
              if (!snapshot.hasData) {
                return const Center(child: CircularProgressIndicator());
              }
              return SafeArea(
                top: false,
                child: Align(
                  alignment: Alignment.topCenter,
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(maxWidth: 1000),
                    child: ListView(
                      padding: const EdgeInsets.all(16),
                      children: widget.builder(snapshot.data!, refresh),
                    ),
                  ),
                ),
              );
            },
          ),
        ),
      ],
    ),
  );
}

Widget learnerTile(
  String title,
  VoidCallback? onTap, {
  String? subtitle,
  IconData icon = Icons.chevron_right,
}) => Card(
  child: ListTile(
    title: Text(title.tr),
    subtitle: subtitle == null ? null : Text(subtitle),
    enabled: onTap != null,
    trailing: onTap == null ? null : Icon(icon),
    onTap: onTap,
  ),
);

class LearnerFormPage extends StatefulWidget {
  const LearnerFormPage({
    super.key,
    required this.title,
    required this.path,
    required this.fields,
    this.method = 'POST',
    this.initial = const {},
    this.extra = const {},
    this.choices = const {},
  });
  final String title, path, method;
  final Map<String, String> fields;
  final Map<String, dynamic> initial, extra;
  final Map<String, Map<String, String>> choices;
  @override
  State<LearnerFormPage> createState() => _LearnerFormPageState();
}

class _LearnerFormPageState extends State<LearnerFormPage> {
  static const dateFields = {
    'exam_date',
    'result_date',
    'issued_on',
    'expires_on',
    'from',
    'to',
  };
  final Map<String, TextEditingController> controllers = {};
  final Set<String> visiblePasswords = {};
  bool busy = false;
  Map<String, String> fieldErrors = {};
  final fieldKeys = <String, GlobalKey>{};
  @override
  void initState() {
    super.initState();
    for (final key in widget.fields.keys) {
      fieldKeys[key] = GlobalKey();
      controllers[key] = TextEditingController(
        text:
            widget.initial[key]?.toString() ??
            (widget.choices[key]?.keys.firstOrNull ?? ''),
      );
    }
  }

  @override
  void dispose() {
    for (final controller in controllers.values) {
      controller.dispose();
    }
    super.dispose();
  }

  Future<void> submit() async {
    if (busy) return;
    setState(() {
      busy = true;
      fieldErrors = {};
    });
    try {
      final result = await LearnerApi.call(
        widget.path,
        method: widget.method,
        data: {
          ...widget.extra,
          ...controllers.map((key, c) => MapEntry(key, c.text)),
        },
      );
      if (!mounted) return;
      Get.back(result: result);
      Get.snackbar('Success'.tr, (result['message'] ?? 'Saved.').toString().tr);
    } on LearnerApiError catch (error) {
      if (!mounted) return;
      final first = widget.fields.keys
          .where(error.fields.containsKey)
          .firstOrNull;
      if (first == null) {
        Get.snackbar('Unable to continue'.tr, error.message.tr);
      } else {
        setState(() => fieldErrors = Map.of(error.fields));
        WidgetsBinding.instance.addPostFrameCallback((_) {
          final field = fieldKeys[first]?.currentContext;
          if (mounted && field != null) {
            Scrollable.ensureVisible(field, alignment: .2);
          }
        });
      }
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text(widget.title.tr)),
    body: SafeArea(
      child: Align(
        alignment: Alignment.topCenter,
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 680),
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                for (final field in widget.fields.entries)
                  Padding(
                    key: fieldKeys[field.key],
                    padding: const EdgeInsets.only(bottom: 18),
                    child: widget.choices.containsKey(field.key)
                        ? DropdownButtonFormField<String>(
                            initialValue:
                                widget.choices[field.key]!.containsKey(
                                  controllers[field.key]!.text,
                                )
                                ? controllers[field.key]!.text
                                : null,
                            isExpanded: true,
                            decoration: InputDecoration(
                              labelText: field.value.tr,
                              errorText: fieldErrors[field.key]?.tr,
                              errorMaxLines: 5,
                              border: const OutlineInputBorder(),
                            ),
                            items: widget.choices[field.key]!.entries
                                .map(
                                  (e) => DropdownMenuItem(
                                    value: e.key,
                                    child: Text(
                                      e.value.tr,
                                      overflow: TextOverflow.ellipsis,
                                    ),
                                  ),
                                )
                                .toList(),
                            onChanged: busy
                                ? null
                                : (value) => setState(() {
                                    controllers[field.key]!.text = value ?? '';
                                    fieldErrors.remove(field.key);
                                  }),
                          )
                        : TextField(
                            controller: controllers[field.key],
                            enabled: !busy,
                            keyboardType: switch (field.key) {
                              'email' => TextInputType.emailAddress,
                              'phone' => TextInputType.phone,
                              'notes' || 'message' => TextInputType.multiline,
                              _ => null,
                            },
                            onChanged: (_) {
                              if (fieldErrors.containsKey(field.key)) {
                                setState(() => fieldErrors.remove(field.key));
                              }
                            },
                            obscureText:
                                field.key.contains('password') &&
                                !visiblePasswords.contains(field.key),
                            autocorrect: !field.key.contains('password'),
                            enableSuggestions: !field.key.contains('password'),
                            maxLines: ['message', 'notes'].contains(field.key)
                                ? 5
                                : 1,
                            decoration: InputDecoration(
                              labelText: field.value.tr,
                              errorText: fieldErrors[field.key]?.tr,
                              errorMaxLines: 5,
                              suffixIcon: field.key.contains('password')
                                  ? IconButton(
                                      tooltip:
                                          (visiblePasswords.contains(field.key)
                                                  ? 'Hide password'
                                                  : 'Show password')
                                              .tr,
                                      icon: Icon(
                                        visiblePasswords.contains(field.key)
                                            ? Icons.visibility_off
                                            : Icons.visibility,
                                      ),
                                      onPressed: () => setState(() {
                                        visiblePasswords.contains(field.key)
                                            ? visiblePasswords.remove(field.key)
                                            : visiblePasswords.add(field.key);
                                      }),
                                    )
                                  : dateFields.contains(field.key)
                                  ? IconButton(
                                      tooltip: 'Choose date'.tr,
                                      icon: const Icon(Icons.calendar_month),
                                      onPressed: busy
                                          ? null
                                          : () async {
                                              final entered = DateTime.tryParse(
                                                controllers[field.key]!.text,
                                              );
                                              final selected =
                                                  await showDatePicker(
                                                    context: context,
                                                    initialDate:
                                                        entered != null &&
                                                            !entered.isBefore(
                                                              DateTime(1900),
                                                            ) &&
                                                            !entered.isAfter(
                                                              DateTime(2200),
                                                            )
                                                        ? entered
                                                        : null,
                                                    firstDate: DateTime(1900),
                                                    lastDate: DateTime(2200),
                                                  );
                                              if (selected != null && mounted) {
                                                setState(
                                                  () => fieldErrors.remove(
                                                    field.key,
                                                  ),
                                                );
                                                controllers[field.key]!.text =
                                                    selected
                                                        .toIso8601String()
                                                        .substring(0, 10);
                                              }
                                            },
                                    )
                                  : null,
                              hintText:
                                  [
                                    'exam_date',
                                    'result_date',
                                    'issued_on',
                                    'expires_on',
                                    'from',
                                    'to',
                                  ].contains(field.key)
                                  ? 'YYYY-MM-DD'
                                  : null,
                              border: const OutlineInputBorder(),
                            ),
                          ),
                  ),
                ElevatedButton(
                  style: ElevatedButton.styleFrom(
                    minimumSize: const Size(0, 48),
                  ),
                  onPressed: busy ? null : submit,
                  child: Text((busy ? 'Saving...' : 'Continue').tr),
                ),
              ],
            ),
          ),
        ),
      ),
    ),
  );
}

Future<void> website(
  String destination, {
  int? attemptId,
  String? calendarScope,
  String? calendarDate,
}) => learnerAction(() async {
  final language = Get.locale?.languageCode ?? 'en';
  final result = await LearnerApi.call(
    'mobile/handoff',
    method: 'POST',
    data: {
      'destination': destination,
      'language': language,
      'practice_language': GetStorage().read('practice_language') ?? language,
      if (attemptId != null) 'attempt_id': attemptId,
      if (calendarScope != null) 'calendar_scope': calendarScope,
      if (calendarDate != null) 'calendar_date': calendarDate,
    },
  );
  await SafeLinks.open(result['data']['url']);
});

/// Defensive payload helpers: backend keys may vary between the web
/// contract and the mobile contract, so pages read through these
/// instead of assuming one exact shape.
List<Map<String, dynamic>> learnerItems(
  Map<String, dynamic> result,
  List<String> keys,
) {
  dynamic found;
  for (final container in [result, result['data']]) {
    if (container is List) {
      found = container;
      break;
    }
    if (container is Map) {
      for (final key in keys) {
        if (container[key] is List) {
          found = container[key];
          break;
        }
      }
      if (found != null) break;
      if (container['data'] is List) {
        found = container['data'];
        break;
      }
    }
  }
  if (found is! List) return const [];
  return [
    for (final item in found)
      if (item is Map) Map<String, dynamic>.from(item),
  ];
}

/// Sample-data label for an API item (school, course, instructor,
/// vehicle, ...). The backend sends `sample_data` (bool) and
/// `sample_data_label` (the exact label, or null) and hides
/// unconfirmed instructors/cars/prices/courses from public users, so
/// only demo users see these fields. Render the label exactly as
/// sent (translated); never invent one for unlabelled data. If the
/// flag is set but the label is missing, fall back to the exact
/// backend wording so sample data is never shown unlabelled.
String sampleDataLabel(dynamic item) {
  if (item is! Map) return '';
  final label = item['sample_data_label'];
  if (label is String && label.trim().isNotEmpty) return label.trim().tr;
  if (item['sample_data'] == true) {
    return 'Sample data, not provided by this school'.tr;
  }
  return '';
}

/// First sample-data label among [items] (e.g. a course and its
/// nested school/vehicle/instructor), or '' when none is sample data.
String firstSampleDataLabel(Iterable<dynamic> items) {
  for (final item in items) {
    final label = sampleDataLabel(item);
    if (label.isNotEmpty) return label;
  }
  return '';
}

String learnerField(Map<dynamic, dynamic> item, List<String> keys) {
  for (final key in keys) {
    final value = item[key];
    if (value != null && value is! Map && value is! List) {
      final text = '$value'.trim();
      if (text.isNotEmpty && text != 'null') return text;
    }
  }
  return '';
}

/// The date exactly as the source published it (no timezone shift),
/// e.g. a notice's original publish_at date.
String originalDateLabel(dynamic value) {
  if (value == null) return '';
  final text = '$value'.trim();
  final match = RegExp(r'^\d{4}-\d{2}-\d{2}').firstMatch(text);
  return match?.group(0) ?? text;
}

/// Groups dated items by Nepal calendar date for the Agenda view.
/// Undated items go last under an empty key.
Map<String, List<dynamic>> agendaGroups(
  List<dynamic> items,
  dynamic Function(dynamic item) dateOf,
) {
  final groups = <String, List<dynamic>>{};
  for (final item in items) {
    var key = '';
    final label = nepalTimeLabel(dateOf(item));
    final match = RegExp(r'^\d{4}-\d{2}-\d{2}').firstMatch(label);
    if (match != null) key = match.group(0)!;
    groups.putIfAbsent(key, () => []).add(item);
  }
  final keys = groups.keys.toList()
    ..sort((a, b) => a.isEmpty ? 1 : (b.isEmpty ? -1 : a.compareTo(b)));
  return {for (final key in keys) key: groups[key]!};
}

/// Formats an API timestamp (ISO-8601, usually UTC) in Nepal time
/// (fixed offset, no DST) with the label.
String nepalTimeLabel(dynamic value) {
  if (value == null) return '';
  var text = '$value'.trim();
  if (text.isEmpty) return text;
  // Naive timestamps from the API are stored UTC.
  if (!text.endsWith('Z') && !RegExp(r'[+-]\d\d:?\d\d$').hasMatch(text)) {
    text = '${text.replaceFirst(' ', 'T')}Z';
  }
  final parsed = DateTime.tryParse(text);
  if (parsed == null) return '$value';
  final nepal = parsed.toUtc().add(const Duration(hours: 5, minutes: 45));
  String two(int n) => n.toString().padLeft(2, '0');
  return '${nepal.year}-${two(nepal.month)}-${two(nepal.day)} '
      '${two(nepal.hour)}:${two(nepal.minute)} Nepal time';
}
