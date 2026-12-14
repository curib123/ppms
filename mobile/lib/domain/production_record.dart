enum RecordStatus {
  all('All statuses'),
  draft('Draft'),
  submitted('Submitted'),
  reversed('Reversed');

  const RecordStatus(this.label);
  final String label;
}

class ProductionRecord {
  ProductionRecord.fromJson(Map<String, dynamic> json)
    : id = json['id'] as String,
      title = json['title'] as String,
      documentNumber = json['document_number'] as String,
      productionDate = json['production_date'] as String,
      status = RecordStatus.values.byName(
        json['reversed_at'] == null ? json['status'] as String : 'reversed',
      ),
      revision = json['revision'].toString(),
      version = json['version'].toString(),
      _worksheetData = {
        for (final key in ['header', 'tables', 'summary', 'worksheet'])
          if (json.containsKey(key)) key: json[key],
      };

  final String id;
  final String title;
  final String documentNumber;
  final String productionDate;
  final RecordStatus status;
  final String revision;
  final String version;
  final Map<String, dynamic> _worksheetData;

  List<RecordSection> get sections {
    final metadata = _object(_worksheetData['worksheet']);
    final header = _fields(_worksheetData['header'], metadata['header']);
    final summary = _fields(_worksheetData['summary'], metadata['summary']);
    final tables = _object(_worksheetData['tables']);
    final definitions = {
      for (final table in _objects(metadata['tables'])) table['key']: table,
    };
    return [
      if (header.isNotEmpty) (title: 'Worksheet details', rows: [header]),
      for (final entry in tables.entries)
        if (entry.value is List && (entry.value as List).isNotEmpty)
          (
            title:
                definitions[entry.key]?['label'] as String? ??
                (entry.key == 'main'
                    ? 'Production entries'
                    : _label(entry.key)),
            rows: [
              for (final row in _objects(entry.value))
                _fields(row, definitions[entry.key]?['columns']),
            ],
          ),
      if (summary.isNotEmpty) (title: 'Summary', rows: [summary]),
    ];
  }

  static List<RecordField> _fields(Object? data, Object? definitions) {
    final values = _object(data);
    final fields = {
      for (final field in _objects(definitions))
        if (field['key'] case final String key) key: field,
    };
    return [
      for (final key in {...fields.keys, ...values.keys})
        if (values[key] case final Object value when value != '')
          (
            label: fields[key]?['label'] as String? ?? _label(key),
            value: switch (value) {
              true => 'Yes',
              false => 'No',
              _ => '$value',
            },
            unit: fields[key]?['unit'] as String?,
          ),
    ];
  }

  static Map<String, dynamic> _object(Object? value) =>
      value is Map<String, dynamic> ? value : const {};

  static Iterable<Map<String, dynamic>> _objects(Object? value) =>
      value is List ? value.whereType<Map<String, dynamic>>() : const [];

  static String _label(String key) => key.isEmpty
      ? key
      : key[0].toUpperCase() + key.substring(1).replaceAll('_', ' ');

  Map<String, dynamic> toJson() => {
    'id': id,
    'title': title,
    'document_number': documentNumber,
    'production_date': productionDate,
    'status': status.name,
    'revision': revision,
    'version': version,
    ..._worksheetData,
  };
}

typedef RecordField = ({String label, String value, String? unit});
typedef RecordSection = ({String title, List<List<RecordField>> rows});

class RecordPage {
  RecordPage.fromJson(Map<String, dynamic> json)
    : total = json['recordsFiltered'] as int,
      records = (json['data'] as List<dynamic>)
          .map((row) => ProductionRecord.fromJson(row as Map<String, dynamic>))
          .toList(growable: false);

  final int total;
  final List<ProductionRecord> records;

  Map<String, dynamic> toJson() => {
    'recordsFiltered': total,
    'data': records.map((record) => record.toJson()).toList(),
  };
}

typedef RecordQuery = ({
  int start,
  int length,
  String search,
  RecordStatus status,
});

class RecordResult<T> {
  const RecordResult(this.value, {this.cached = false});

  final T value;
  final bool cached;
}
