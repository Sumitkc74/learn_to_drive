import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'common.dart';
import 'package:learn_to_drive/Services/learner_api.dart';

Widget calendarTile(String scope) => learnerTile(
  'Lesson calendar',
  () => Get.to(() => LessonCalendar(scope: scope)),
  icon: Icons.calendar_month_outlined,
);

class LessonCalendar extends StatefulWidget {
  const LessonCalendar({super.key, required this.scope});
  final String scope;

  @override
  State<LessonCalendar> createState() => _LessonCalendarState();
}

class _LessonCalendarState extends State<LessonCalendar> {
  late String scope = widget.scope;
  String view = 'month';
  bool submitting = false;
  int revision = 0;

  Future<void> book(Map<String, dynamic> event) async {
    if (submitting) return;
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        scrollable: true,
        title: Text('Confirm course booking'.tr),
        content: Text(
          [
            event['schoolName'],
            event['title'],
            "${event['start']} ${'Nepal time'.tr}",
            "NPR ${event['price']}",
            if (event['practice'] == true)
              'Practice mode. This action updates your account and notifications. Payments are simulated, and practice bookings do not reserve a real seat or contact a school.'
                  .tr,
          ].join('\n'),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: Text('Cancel'.tr),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: Text('Confirm course booking'.tr),
          ),
        ],
      ),
    );
    if (confirmed != true || !mounted || submitting) return;
    setState(() => submitting = true);
    try {
      await learnerAction(() async {
        final result = await LearnerApi.call(
          "learner/courses/${event['id']}/book",
          method: 'POST',
        );
        if (!mounted) return;
        Get.snackbar(
          'Success'.tr,
          (result['message'] ?? 'Booked').toString().tr,
        );
      });
    } finally {
      if (mounted) {
        setState(() {
          submitting = false;
          revision++;
        });
      }
    }
  }

  DateTime? selected;
  final filters = <String, String>{};
  static const labels = {
    'mine': 'My calendar',
    'browse': 'Available courses',
    'teach': 'Teaching',
    'school': 'My school',
    'month': 'Month',
    'week': 'Week',
    'day': 'Day',
    'agenda': 'Agenda',
    'schoolName': 'School',
    'teacher': 'Instructor',
    'title': 'Car',
    'status': 'Status',
  };
  Color statusColor(String status) => switch (status) {
    'Available' => const Color(0xff169967),
    'Booked' || 'Scheduled' => const Color(0xff4285e6),
    'Pending' || 'Seat held' => const Color(0xffdb9b00),
    'Cancelled' => const Color(0xffe24f52),
    'Recurring' => const Color(0xff9961dd),
    _ => const Color(0xff8793a1),
  };

  String iso(DateTime d) => d.toIso8601String().substring(0, 10);
  DateTime parse(String s) => DateTime.parse('${s}T00:00:00Z');
  void move(DateTime day, int direction) {
    setState(() {
      if (view == 'week' || view == 'day') {
        selected = day.add(
          Duration(days: direction * (view == 'week' ? 7 : 1)),
        );
      } else {
        final month = day.month + direction;
        final last = DateTime.utc(day.year, month + 1, 0).day;
        selected = DateTime.utc(
          day.year,
          month,
          day.day > last ? last : day.day,
        );
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    final path = Uri(
      path: 'learner/calendar',
      queryParameters: {
        'scope': scope,
        'view': view,
        if (selected != null) 'date': iso(selected!),
        ...filters,
      },
    ).toString();
    return LearnerDataPage(
      key: ValueKey((path, revision)),
      title: 'Lesson calendar',
      path: path,
      builder: (result, refresh) {
        final data = result['data'] as Map<String, dynamic>;
        final day = parse(data['date']);
        final start = parse(data['start']);
        final end = parse(data['end']);
        final loc = MaterialLocalizations.of(context);
        final events = (data['events'] as List).cast<Map<String, dynamic>>();
        final grouped = <String, List<Map<String, dynamic>>>{};
        for (final e in events) {
          grouped
              .putIfAbsent(e['start'].toString().substring(0, 10), () => [])
              .add(e);
        }
        final visible = view == 'agenda' || view == 'week'
            ? grouped
            : {iso(day): grouped[iso(day)] ?? <Map<String, dynamic>>[]};
        final first = start.subtract(Duration(days: start.weekday % 7));
        final count = ((end.difference(first).inDays + 6) ~/ 7) * 7;
        final options = data['options'];
        final choices = <String, Map<String, String>>{
          for (final pair in {
            'school': 'schoolName',
            'instructor': 'teacher',
            'car': 'title',
          }.entries)
            pair.key: {
              if (options[pair.key] is Map)
                for (final item in (options[pair.key] as Map).entries)
                  item.key.toString(): item.value.toString(),
            },
          'status': {
            for (final state in [
              'Available',
              'Booked',
              'Pending',
              'Recurring',
              'Completed',
              'Cancelled',
              'Scheduled',
              'Seat held',
              'Past',
            ])
              state: state.tr,
          },
        };
        return [
          Wrap(
            spacing: 8,
            children: [
              for (final key in data['scopes'])
                ChoiceChip(
                  label: Text(labels[key]!.tr),
                  selected: scope == key,
                  onSelected: (_) => setState(() {
                    scope = key;
                    filters.clear();
                  }),
                ),
            ],
          ),
          Wrap(
            spacing: 8,
            children: [
              for (final key in ['month', 'week', 'day', 'agenda'])
                ChoiceChip(
                  label: Text(labels[key]!.tr),
                  selected: view == key,
                  onSelected: (_) => setState(() => view = key),
                ),
            ],
          ),
          Row(
            children: [
              IconButton(
                tooltip: 'Previous'.tr,
                icon: const Icon(Icons.chevron_left),
                onPressed: () => move(day, -1),
              ),
              Expanded(
                child: TextButton(
                  onPressed: () async {
                    final picked = await showDatePicker(
                      context: context,
                      initialDate: day,
                      firstDate: DateTime(1900, 1, 2),
                      lastDate: DateTime(2199, 12, 31),
                    );
                    if (picked != null && mounted) {
                      setState(
                        () => selected = DateTime.utc(
                          picked.year,
                          picked.month,
                          picked.day,
                        ),
                      );
                    }
                  },
                  child: Text(
                    view == 'day'
                        ? loc.formatMediumDate(day)
                        : loc.formatMonthYear(day),
                    textAlign: TextAlign.center,
                  ),
                ),
              ),
              IconButton(
                tooltip: 'Next'.tr,
                icon: const Icon(Icons.chevron_right),
                onPressed: () => move(day, 1),
              ),
            ],
          ),
          Wrap(
            alignment: WrapAlignment.spaceBetween,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              TextButton(
                onPressed: () =>
                    setState(() => selected = parse(data['today'])),
                child: Text('Today'.tr),
              ),
              Text('Nepal time'.tr),
            ],
          ),
          ExpansionTile(
            key: const PageStorageKey('lesson-calendar-filters'),
            title: Text('${'Filters'.tr} (${filters.length})'),
            children: [
              for (final key in choices.keys)
                DropdownButtonFormField<String>(
                  isExpanded: true,
                  initialValue: filters[key] ?? '',
                  decoration: InputDecoration(
                    labelText: ({
                      'school': 'School',
                      'instructor': 'Instructor',
                      'car': 'Car',
                      'status': 'Status',
                    }[key]!).tr,
                  ),
                  items: [
                    DropdownMenuItem(value: '', child: Text('All'.tr)),
                    if (filters[key] != null &&
                        !choices[key]!.containsKey(filters[key]))
                      DropdownMenuItem(
                        value: filters[key],
                        child: Text('#${filters[key]}'),
                      ),
                    for (final option in choices[key]!.entries)
                      DropdownMenuItem(
                        value: option.key,
                        child: Text(
                          option.value,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                  ],
                  onChanged: (value) => setState(() {
                    if (value == null || value.isEmpty) {
                      filters.remove(key);
                    } else {
                      filters[key] = value;
                    }
                  }),
                ),
              if (filters.isNotEmpty)
                TextButton(
                  onPressed: () => setState(filters.clear),
                  child: Text('Clear'.tr),
                ),
            ],
          ),
          if (data['truncated'] == true)
            Text('Some events are hidden. Open a week or day to see more.'.tr),
          if (view == 'month' || view == 'week')
            Builder(
              builder: (context) {
                final colors = Theme.of(context).colorScheme;
                final height = MediaQuery.textScalerOf(context).scale(16) + 36;
                return Table(
                  children: [
                    TableRow(
                      children: [
                        for (final name in loc.narrowWeekdays)
                          Center(child: Text(name)),
                      ],
                    ),
                    for (var i = 0; i < count; i += 7)
                      TableRow(
                        children: List.generate(7, (j) {
                          final d = first.add(Duration(days: i + j));
                          if (d.isBefore(start) || !d.isBefore(end)) {
                            return const SizedBox.shrink();
                          }
                          final n = grouped[iso(d)]?.length ?? 0;
                          final active = iso(d) == iso(day);
                          return Semantics(
                            button: true,
                            selected: active,
                            label:
                                '${loc.formatFullDate(d)}, ${'Lessons'.tr}: $n',
                            child: InkWell(
                              onTap: () => setState(() {
                                selected = d;
                                if (view == 'week') view = 'day';
                              }),
                              child: Container(
                                height: height,
                                margin: const EdgeInsets.all(1),
                                decoration: BoxDecoration(
                                  color: active
                                      ? const Color(0xffffde17)
                                      : colors.surfaceContainerLow,
                                  border: iso(d) == data['today']
                                      ? Border.all(color: colors.primary)
                                      : null,
                                  borderRadius: BorderRadius.circular(8),
                                ),
                                child: ExcludeSemantics(
                                  child: Column(
                                    mainAxisAlignment: MainAxisAlignment.center,
                                    children: [
                                      Flexible(
                                        child: FittedBox(
                                          child: Text(
                                            '${d.day}',
                                            style: TextStyle(
                                              color: active
                                                  ? Colors.black
                                                  : colors.onSurface,
                                              fontWeight: FontWeight.bold,
                                            ),
                                          ),
                                        ),
                                      ),
                                      if (n > 0)
                                        Icon(
                                          Icons.circle,
                                          size: 8,
                                          color: active
                                              ? Colors.black
                                              : colors.primary,
                                        ),
                                    ],
                                  ),
                                ),
                              ),
                            ),
                          );
                        }),
                      ),
                  ],
                );
              },
            ),
          if (visible.isEmpty) Text('No lessons match these filters.'.tr),
          for (final group in visible.entries) ...[
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 12),
              child: Text(
                loc.formatFullDate(parse(group.key)),
                style: Theme.of(context).textTheme.titleMedium,
              ),
            ),
            if (group.value.isEmpty) Text('No lessons on this date.'.tr),
            for (final e in group.value)
              Card(
                clipBehavior: Clip.antiAlias,
                child: Container(
                  decoration: BoxDecoration(
                    border: Border(
                      left: BorderSide(
                        width: 5,
                        color: statusColor(e['status'].toString()),
                      ),
                    ),
                  ),
                  padding: const EdgeInsets.all(14),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        "${e['start'].substring(11)} – ${e['end'].startsWith(group.key) ? e['end'].substring(11) : e['end']}",
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      if (e['kind'] != 'lesson')
                        Text(
                          ({
                                    'class': 'Batch class',
                                    'package': 'Package appointment',
                                    'request': 'Private session request',
                                  }[e['kind']] ??
                                  '')
                              .tr,
                        ),
                      Text(
                        [
                          e['title'],
                          e['schoolName'],
                          e['teacher'],
                        ].whereType<String>().join(' · '),
                      ),
                      if (e['recurring'] == true)
                        Wrap(
                          crossAxisAlignment: WrapCrossAlignment.center,
                          spacing: 6,
                          children: [
                            Icon(
                              Icons.repeat,
                              size: 18,
                              color: statusColor('Recurring'),
                            ),
                            Text('Recurring'.tr),
                          ],
                        ),
                      Text(
                        [
                          e['status'].toString().tr,
                          if (e['practice'] == true) 'Practice mode'.tr,
                          if (e['price'] != null) "NPR ${e['price']}",
                        ].join(' · '),
                      ),
                      if (e['sample'] == true)
                        Text('Sample data, not provided by this school'.tr),
                      if (scope == 'browse' &&
                          e['canBook'] != false &&
                          e['status'] == 'Available')
                        FilledButton(
                          onPressed: submitting ? null : () => book(e),
                          child: Text('Book this course'.tr),
                        ),
                    ],
                  ),
                ),
              ),
            OutlinedButton.icon(
              onPressed: () => website(
                'calendar',
                calendarScope: scope,
                calendarDate: group.key,
              ),
              icon: const Icon(Icons.open_in_browser),
              label: Text('Continue on website'.tr),
            ),
          ],
        ];
      },
    );
  }
}
