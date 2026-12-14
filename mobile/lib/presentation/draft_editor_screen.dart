import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:ppms_mobile/domain/offline_production.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'draft_editor_view_model.dart';
import 'workspace_view_model.dart';

class DraftEditorRoute extends ConsumerWidget {
  const DraftEditorRoute({super.key, required this.session, required this.id});
  final Session session;
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final workspace = ref.watch(workspaceViewModelProvider(session));
    return workspace.when(
      loading: () =>
          const Scaffold(body: Center(child: CircularProgressIndicator())),
      error: (_, _) => Scaffold(
        appBar: AppBar(),
        body: const Center(child: Text('Could not read this worksheet.')),
      ),
      data: (view) {
        final draft = view.data.drafts
            .where((item) => item.id == id)
            .firstOrNull;
        if (draft == null) {
          return Scaffold(
            appBar: AppBar(),
            body: const Center(
              child: Text('Worksheet unavailable on this device.'),
            ),
          );
        }
        return _DraftEditor(
          key: ValueKey((draft.id, draft.status)),
          args: (draft: draft, session: session),
          lookups: view.data.pack?.lookups ?? const {},
        );
      },
    );
  }
}

class _DraftEditor extends ConsumerStatefulWidget {
  const _DraftEditor({super.key, required this.args, required this.lookups});
  final DraftEditorArgs args;
  final Map<String, List<ReferenceOption>> lookups;

  @override
  ConsumerState<_DraftEditor> createState() => _DraftEditorState();
}

class _DraftEditorState extends ConsumerState<_DraftEditor> {
  late final _provider = draftEditorProvider(widget.args);
  bool _busy = false;
  bool _confirmingExit = false;
  String? _error;

  Future<void> _confirmExit(bool didPop, Object? result) async {
    if (didPop || _busy || _confirmingExit) return;
    _confirmingExit = true;
    FocusScope.of(context).unfocus();
    final discard = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Discard unsaved changes?'),
        content: const Text(
          'Your last saved draft will still be on this device.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Keep editing'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            child: const Text('Discard changes'),
          ),
        ],
      ),
    );
    _confirmingExit = false;
    if (mounted && discard == true) Navigator.of(context).pop();
  }

  Future<void> _save({required bool queue}) async {
    FocusScope.of(context).unfocus();
    final router = GoRouter.of(context);
    final navigator = Navigator.of(context);
    final route = ModalRoute.of(context);
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(_provider.notifier).save(queue: queue);
      if (navigator.mounted && route?.isCurrent == true) {
        if (navigator.canPop()) {
          navigator.pop();
        } else {
          router.go('/workspace');
        }
      }
    } on PpmsFailure catch (error) {
      if (mounted) setState(() => _error = error.message);
    } catch (_) {
      if (mounted) {
        setState(() => _error = 'Could not save the worksheet on this device.');
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final draft = ref.watch(_provider);
    final model = ref.read(_provider.notifier);
    final editable = draft.editable && !_busy;
    final error = draft.error;
    return PopScope(
      canPop: !_busy && identical(draft, widget.args.draft),
      onPopInvokedWithResult: _confirmExit,
      child: Scaffold(
        appBar: AppBar(title: Text(draft.worksheet.number)),
        body: SafeArea(
          child: Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 720),
              child: ListView(
                padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
                children: [
                  Text(
                    draft.worksheet.title,
                    style: Theme.of(context).textTheme.headlineSmall,
                  ),
                  Text(
                    'Revision ${draft.worksheet.revision} · ${draft.status.label}',
                  ),
                  if (error != null)
                    Padding(
                      padding: const EdgeInsets.only(top: 12),
                      child: Semantics(
                        liveRegion: true,
                        child: Text(
                          error,
                          style: TextStyle(
                            color: Theme.of(context).colorScheme.error,
                          ),
                        ),
                      ),
                    ),
                  const SizedBox(height: 16),
                  OutlinedButton.icon(
                    icon: const Icon(Icons.calendar_today_outlined),
                    label: Text('Production date · ${draft.date}'),
                    onPressed: !editable
                        ? null
                        : () async {
                            final selected = DateTime.parse(draft.date);
                            final date = await showDatePicker(
                              context: context,
                              initialDate: selected,
                              firstDate: DateTime(2000),
                              lastDate: DateTime(2100),
                            );
                            if (date != null && mounted) {
                              model.setDate(calendarDate(date));
                            }
                          },
                  ),
                  const SizedBox(height: 12),
                  for (final field in draft.worksheet.header)
                    if (model.shows(field, draft.header))
                      _WorksheetInput(
                        key: ValueKey(field.key),
                        field: field,
                        value: draft.header[field.key],
                        enabled: editable,
                        options:
                            widget.lookups[field.referenceType] ?? const [],
                        changed: (value) => model.setHeader(field.key, value),
                      ),
                  for (final table in draft.worksheet.tables)
                    _TableEditor(
                      key: ValueKey(table.key),
                      table: table,
                      rows: draft.tables[table.key] ?? const [],
                      header: draft.header,
                      lookups: widget.lookups,
                      model: model,
                      editable: editable,
                    ),
                ],
              ),
            ),
          ),
        ),
        bottomNavigationBar: !draft.editable
            ? null
            : SafeArea(
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(16, 6, 16, 12),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      if (_error case final message?)
                        Padding(
                          padding: const EdgeInsets.only(bottom: 6),
                          child: Text(
                            message,
                            style: TextStyle(
                              color: Theme.of(context).colorScheme.error,
                            ),
                          ),
                        ),
                      if (_busy) const LinearProgressIndicator(),
                      Row(
                        children: [
                          Expanded(
                            child: OutlinedButton(
                              onPressed: editable
                                  ? () => _save(queue: false)
                                  : null,
                              child: const Text('Save draft'),
                            ),
                          ),
                          const SizedBox(width: 8),
                          Expanded(
                            child: FilledButton(
                              onPressed: editable
                                  ? () => _save(queue: true)
                                  : null,
                              child: const Text('Queue submission'),
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
              ),
      ),
    );
  }
}

class _TableEditor extends StatefulWidget {
  const _TableEditor({
    super.key,
    required this.table,
    required this.rows,
    required this.header,
    required this.lookups,
    required this.model,
    required this.editable,
  });

  final WorksheetTable table;
  final List<Values> rows;
  final Values header;
  final Map<String, List<ReferenceOption>> lookups;
  final DraftEditorViewModel model;
  final bool editable;

  @override
  State<_TableEditor> createState() => _TableEditorState();
}

class _TableEditorState extends State<_TableEditor> {
  int _index = 0;
  int _revision = 0;

  @override
  Widget build(BuildContext context) {
    final table = widget.table;
    final rows = widget.rows;
    final index = rows.isEmpty ? 0 : _index.clamp(0, rows.length - 1);
    final active = rows.isEmpty ? null : rows[index];
    final values = {...widget.header, ...?active};
    return Padding(
      padding: const EdgeInsets.only(top: 18),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(table.label, style: Theme.of(context).textTheme.titleMedium),
          Row(
            children: [
              if (active != null) ...[
                IconButton(
                  tooltip: 'Previous row',
                  onPressed: index == 0
                      ? null
                      : () => setState(() => _index = index - 1),
                  icon: const Icon(Icons.chevron_left),
                ),
                Text('Row ${index + 1} of ${rows.length}'),
                IconButton(
                  tooltip: 'Next row',
                  onPressed: index + 1 >= rows.length
                      ? null
                      : () => setState(() => _index = index + 1),
                  icon: const Icon(Icons.chevron_right),
                ),
              ] else
                const Text('No rows'),
              const Spacer(),
              if (active != null && widget.editable)
                IconButton(
                  tooltip: 'Remove row',
                  icon: const Icon(Icons.remove_circle_outline),
                  onPressed: () {
                    FocusScope.of(context).unfocus();
                    widget.model.removeRow(table.key, index);
                    setState(() {
                      _index = index;
                      _revision++;
                    });
                  },
                ),
              if (widget.editable)
                IconButton(
                  tooltip: 'Add row',
                  icon: const Icon(Icons.add_circle_outline),
                  onPressed: rows.length >= table.maximum
                      ? null
                      : () {
                          FocusScope.of(context).unfocus();
                          widget.model.addRow(table);
                          setState(() => _index = rows.length);
                        },
                ),
            ],
          ),
          if (active != null)
            for (final field in table.columns)
              if (widget.model.shows(field, values))
                _WorksheetInput(
                  key: ValueKey((table.key, field.key, index, _revision)),
                  field: field,
                  value: active[field.key],
                  enabled: widget.editable,
                  options: widget.lookups[field.referenceType] ?? const [],
                  changed: (value) =>
                      widget.model.setField(table.key, index, field.key, value),
                ),
        ],
      ),
    );
  }
}

class _WorksheetInput extends StatelessWidget {
  const _WorksheetInput({
    super.key,
    required this.field,
    required this.value,
    required this.enabled,
    required this.options,
    required this.changed,
  });

  final WorksheetField field;
  final Object? value;
  final bool enabled;
  final List<ReferenceOption> options;
  final ValueChanged<Object?> changed;

  @override
  Widget build(BuildContext context) {
    final label = '${field.label}${field.required ? ' *' : ''}';
    final text = switch (value) {
      true => '1',
      false => '0',
      null => '',
      _ => '$value',
    };
    final input = switch (field.type) {
      'select' => _choices(label, text, {
        for (final option in field.options) option: option,
      }),
      'boolean' => _choices(label, text, const {'1': 'Yes', '0': 'No'}),
      _ when field.referenceType != null => _reference(context, label, text),
      _ => TextFormField(
        initialValue: text,
        enabled: enabled,
        decoration: InputDecoration(
          labelText: label,
          suffixText: field.unit,
          hintText: switch (field.type) {
            'date' => 'YYYY-MM-DD',
            'time' => 'HH:MM',
            'datetime' => 'YYYY-MM-DD HH:MM',
            _ => null,
          },
        ),
        keyboardType: switch (field.type) {
          'number' => const TextInputType.numberWithOptions(signed: true),
          'decimal' => const TextInputType.numberWithOptions(
            decimal: true,
            signed: true,
          ),
          'date' || 'time' || 'datetime' => TextInputType.datetime,
          _ => TextInputType.text,
        },
        onChanged: changed,
      ),
    };
    return Padding(padding: const EdgeInsets.only(bottom: 12), child: input);
  }

  Widget _choices(String label, String text, Map<String, String> choices) =>
      DropdownButtonFormField<String>(
        initialValue: choices.containsKey(text) ? text : '',
        isExpanded: true,
        decoration: InputDecoration(labelText: label),
        items: [
          const DropdownMenuItem(value: '', child: Text('Select')),
          for (final option in choices.entries)
            DropdownMenuItem(value: option.key, child: Text(option.value)),
        ],
        onChanged: enabled ? changed : null,
      );

  Widget _reference(BuildContext context, String label, String text) {
    final name =
        options.where((option) => option.value == text).firstOrNull?.label ??
        text;
    return InkWell(
      onTap: !enabled
          ? null
          : () async {
              FocusScope.of(context).unfocus();
              final result = await showModalBottomSheet<String>(
                context: context,
                useSafeArea: true,
                showDragHandle: true,
                isScrollControlled: true,
                builder: (_) =>
                    _ReferencePicker(label: field.label, options: options),
              );
              if (result != null && context.mounted) changed(result);
            },
      child: InputDecorator(
        decoration: InputDecoration(
          labelText: label,
          enabled: enabled,
          suffixIcon: const Icon(Icons.arrow_drop_down),
        ),
        child: Text(name.isEmpty ? 'Select' : name),
      ),
    );
  }
}

class _ReferencePicker extends StatefulWidget {
  const _ReferencePicker({required this.label, required this.options});
  final String label;
  final List<ReferenceOption> options;

  @override
  State<_ReferencePicker> createState() => _ReferencePickerState();
}

class _ReferencePickerState extends State<_ReferencePicker> {
  String _search = '';

  @override
  Widget build(BuildContext context) {
    final options = widget.options
        .where((item) => item.label.toLowerCase().contains(_search))
        .toList();
    return Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: FractionallySizedBox(
        heightFactor: 0.7,
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: TextField(
                decoration: InputDecoration(
                  labelText: 'Search ${widget.label}',
                ),
                onChanged: (value) =>
                    setState(() => _search = value.trim().toLowerCase()),
              ),
            ),
            TextButton(
              onPressed: () => Navigator.of(context).pop(''),
              child: const Text('Clear selection'),
            ),
            Expanded(
              child: options.isEmpty
                  ? const Center(child: Text('No saved options found.'))
                  : ListView.builder(
                      itemCount: options.length,
                      itemBuilder: (context, index) => ListTile(
                        title: Text(options[index].label),
                        onTap: () =>
                            Navigator.of(context).pop(options[index].value),
                      ),
                    ),
            ),
          ],
        ),
      ),
    );
  }
}
