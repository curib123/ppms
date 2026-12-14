import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:ppms_mobile/domain/offline_production.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'workspace_view_model.dart';

typedef DraftEditorArgs = ({LocalDraft draft, Session session});

final draftEditorProvider = NotifierProvider.autoDispose
    .family<DraftEditorViewModel, LocalDraft, DraftEditorArgs>(
      DraftEditorViewModel.new,
    );

class DraftEditorViewModel extends Notifier<LocalDraft> {
  DraftEditorViewModel(this.args);

  final DraftEditorArgs args;

  @override
  LocalDraft build() => args.draft;

  void setDate(String date) => _update(date: date);

  void setHeader(String key, Object? value) =>
      _update(header: {...state.header, key: _value(value)});

  void setField(String table, int index, String key, Object? value) {
    final rows = [...state.tables[table]!];
    rows[index] = {...rows[index], key: _value(value)};
    _update(tables: {...state.tables, table: rows});
  }

  void addRow(WorksheetTable table) {
    final rows = state.tables[table.key] ?? const <Values>[];
    if (rows.length >= table.maximum ||
        state.tables.values.fold<int>(
              0,
              (total, rows) => total + rows.length,
            ) >=
            500) {
      return;
    }
    final defaults = worksheetDefaults(
      table.columns,
      args.session.userId,
      plantNow(),
    );
    _update(
      tables: {
        ...state.tables,
        table.key: [...rows, defaults],
      },
    );
  }

  void removeRow(String table, int index) {
    final rows = [...state.tables[table]!]..removeAt(index);
    _update(tables: {...state.tables, table: rows});
  }

  Future<void> save({required bool queue}) async {
    if (queue) _validate();
    await ref
        .read(workspaceViewModelProvider(args.session).notifier)
        .save(state, queue: queue);
  }

  bool shows(WorksheetField field, Values context) =>
      !field.calculated &&
      (_conditionNeedsServer(field) || field.visible(context));

  bool _conditionNeedsServer(WorksheetField field) {
    final condition = field.condition;
    if (condition == null) return false;
    return [
      ...state.worksheet.header,
      for (final table in state.worksheet.tables) ...table.columns,
    ].any(
      (ancestor) => ancestor.key == condition['field'] && ancestor.calculated,
    );
  }

  void _validate() {
    if (DateTime.tryParse(state.date) == null) {
      throw const PpmsFailure('Select a production date.');
    }
    void requiredFields(
      List<WorksheetField> fields,
      Values values,
      Values context,
      String section,
    ) {
      for (final field in fields) {
        final value = values[field.key];
        if (field.required &&
            !field.calculated &&
            !_conditionNeedsServer(field) &&
            field.visible(context) &&
            (value == null || (value is String && value.trim().isEmpty))) {
          throw PpmsFailure('$section · Enter ${field.label}.');
        }
      }
    }

    requiredFields(
      state.worksheet.header,
      state.header,
      state.header,
      'Worksheet details',
    );
    for (final table in state.worksheet.tables) {
      final rows = state.tables[table.key] ?? const <Values>[];
      if (rows.length < table.minimum) {
        throw PpmsFailure(
          '${table.label} requires at least ${table.minimum} rows.',
        );
      }
      for (final (index, row) in rows.indexed) {
        requiredFields(table.columns, row, {
          ...state.header,
          ...row,
        }, '${table.label} · Row ${index + 1}');
      }
    }
  }

  static Object? _value(Object? value) => value == '' ? null : value;

  void _update({String? date, Values? header, TableValues? tables}) {
    state = LocalDraft(
      id: state.id,
      owner: state.owner,
      worksheet: state.worksheet,
      date: date ?? state.date,
      header: header ?? state.header,
      tables: tables ?? state.tables,
      status: state.status,
      error: state.error,
    );
  }
}
