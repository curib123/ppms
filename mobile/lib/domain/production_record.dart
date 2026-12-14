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
      version = json['version'].toString();

  final String id;
  final String title;
  final String documentNumber;
  final String productionDate;
  final RecordStatus status;
  final String revision;
  final String version;

  Map<String, dynamic> toJson() => {
    'id': id,
    'title': title,
    'document_number': documentNumber,
    'production_date': productionDate,
    'status': status.name,
    'revision': revision,
    'version': version,
  };
}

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
