typedef Values = Map<String, dynamic>;
typedef TableValues = Map<String, List<Values>>;

class OfflinePack {
  OfflinePack.fromJson(Values json)
    : owner = json['owner'] as String,
      preparedAt = DateTime.fromMillisecondsSinceEpoch(
        json['preparedAt'] as int,
      ),
      forms = (json['forms'] as List)
          .cast<Values>()
          .map(Worksheet.fromJson)
          .toList(),
      lookups = (json['lookups'] as Values).map(
        (key, options) => MapEntry(
          key,
          (options as List)
              .cast<Values>()
              .map(ReferenceOption.fromJson)
              .toList(),
        ),
      );

  final String owner;
  final DateTime preparedAt;
  final List<Worksheet> forms;
  final Map<String, List<ReferenceOption>> lookups;
}

class Worksheet {
  Worksheet.fromJson(this.json)
    : id = json['id'] as int,
      title = json['title'] as String,
      number = json['document_number'] as String,
      revision = json['revision'] as int,
      header = (json['header'] as List)
          .cast<Values>()
          .map(WorksheetField.fromJson)
          .toList(),
      tables = (json['tables'] as List)
          .cast<Values>()
          .map(WorksheetTable.fromJson)
          .toList();

  final Values json;
  final int id;
  final String title;
  final String number;
  final int revision;
  final List<WorksheetField> header;
  final List<WorksheetTable> tables;
}

class WorksheetTable {
  WorksheetTable.fromJson(Values json)
    : key = json['key'] as String,
      label = json['label'] as String,
      minimum = json['min_rows'] as int? ?? 0,
      maximum = json['max_rows'] as int? ?? 500,
      columns = (json['columns'] as List)
          .cast<Values>()
          .map(WorksheetField.fromJson)
          .toList();

  final String key;
  final String label;
  final int minimum;
  final int maximum;
  final List<WorksheetField> columns;
}

class WorksheetField {
  WorksheetField.fromJson(Values json)
    : key = json['key'] as String,
      label = json['label'] as String,
      type = json['type'] as String,
      unit = json['unit'] as String?,
      required = json['required'] == true,
      calculated = json['formula'] != null,
      options = (json['options'] as List? ?? []).cast<String>(),
      condition = json['visible_when'] as Values?,
      defaultValue = json['default'];

  final String key;
  final String label;
  final String type;
  final String? unit;
  final bool required;
  final bool calculated;
  final List<String> options;
  final Values? condition;
  final Object? defaultValue;

  String? get referenceType => switch (type) {
    'lot_reference' => 'lots',
    'supplier_reference' => 'suppliers',
    'equipment_reference' => 'equipment',
    'location_reference' => 'storage_locations',
    'personnel_reference' => 'personnel',
    'material_reference' => 'materials',
    _ => null,
  };

  bool visible(Values context) {
    final rule = condition;
    if (rule == null) return true;
    String normalize(Object? value) => switch (value) {
      true => '1',
      false => '0',
      null => '',
      _ => '$value',
    };
    final matches =
        normalize(context[rule['field']]) == normalize(rule['value']);
    return rule['operator'] == 'eq' ? matches : !matches;
  }
}

class ReferenceOption {
  ReferenceOption.fromJson(Values json)
    : value = json['value'] as String,
      label = json['label'] as String;

  final String value;
  final String label;
}

enum DraftStatus {
  draft('Local draft'),
  queued('Awaiting sync'),
  rejected('Needs correction'),
  posted('Submitted');

  const DraftStatus(this.label);
  final String label;
}

class LocalDraft {
  const LocalDraft({
    required this.id,
    required this.owner,
    required this.worksheet,
    required this.date,
    required this.header,
    required this.tables,
    this.status = DraftStatus.draft,
    this.error,
  });

  factory LocalDraft.fromJson(Values json) => LocalDraft(
    id: json['id'] as String,
    owner: json['owner'] as String,
    worksheet: Worksheet.fromJson(json['worksheet'] as Values),
    date: json['date'] as String,
    header: json['header'] as Values,
    tables: (json['tables'] as Values).map(
      (key, rows) => MapEntry(key, (rows as List).cast<Values>()),
    ),
    status: DraftStatus.values.byName(json['status'] as String),
    error: json['error'] as String?,
  );

  final String id;
  final String owner;
  final Worksheet worksheet;
  final String date;
  final Values header;
  final TableValues tables;
  final DraftStatus status;
  final String? error;

  bool get editable =>
      status == DraftStatus.draft || status == DraftStatus.rejected;

  LocalDraft withStatus(DraftStatus status, {String? error}) => LocalDraft(
    id: id,
    owner: owner,
    worksheet: worksheet,
    date: date,
    header: header,
    tables: tables,
    status: status,
    error: error,
  );

  Map<String, dynamic> toJson() => {
    'id': id,
    'owner': owner,
    'worksheet': worksheet.json,
    'date': date,
    'header': header,
    'tables': tables,
    'status': status.name,
    'error': error,
  };

  Map<String, dynamic> submission(
    String saveOperation,
    String submitOperation,
  ) => {
    'owner': owner,
    'record': {
      'id': id,
      'version': 0,
      'operation_id': saveOperation,
      'form_version_id': worksheet.id,
      'production_date': date,
      'header': header,
      'tables': tables,
    },
    'submit_operation_id': submitOperation,
  };
}

class Workspace {
  const Workspace(this.pack, this.drafts);

  final OfflinePack? pack;
  final List<LocalDraft> drafts;

  int get queued =>
      drafts.where((draft) => draft.status == DraftStatus.queued).length;
}

DateTime plantNow() => DateTime.now().toUtc().add(const Duration(hours: 8));

String calendarDate(DateTime value) => value.toIso8601String().substring(0, 10);

Values worksheetDefaults(
  List<WorksheetField> fields,
  String userId,
  DateTime now,
) => {
  for (final field in fields)
    if (field.defaultValue != null)
      field.key: switch (field.defaultValue) {
        r'$today' => calendarDate(now),
        r'$now' => now.toIso8601String().substring(0, 19),
        r'$user' => userId,
        _ => field.defaultValue,
      },
};
