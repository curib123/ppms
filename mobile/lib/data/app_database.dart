import 'dart:convert';
import 'package:ppms_mobile/domain/offline_production.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'package:sqflite/sqflite.dart';

class AppDatabase {
  AppDatabase({DatabaseFactory? factory, this._path})
    : _factory = factory ?? databaseFactory;

  final DatabaseFactory _factory;
  final String? _path;
  Future<Database>? _opening;

  Future<Database> get _database => _opening ??= _open();

  Future<Database> _open() async {
    final path =
        _path ?? '${await _factory.getDatabasesPath()}/ppmts_mobile.db';
    return _factory.openDatabase(
      path,
      options: OpenDatabaseOptions(
        version: 1,
        onCreate: (db, _) async {
          await db.execute('''
          CREATE TABLE snapshots (
            scope TEXT NOT NULL, resource TEXT NOT NULL, payload TEXT NOT NULL,
            PRIMARY KEY (scope, resource)
          )
        ''');
          await db.execute('''
          CREATE TABLE local_drafts (
            scope TEXT NOT NULL, id TEXT NOT NULL, status TEXT NOT NULL,
            document TEXT NOT NULL, envelope TEXT, queued_at INTEGER,
            updated_at INTEGER NOT NULL, PRIMARY KEY (scope, id)
          )
        ''');
          await db.execute(
            'CREATE INDEX queued_drafts ON local_drafts(scope, status, queued_at)',
          );
        },
      ),
    );
  }

  Future<void> close() async => (await _opening)?.close();

  Future<Values?> snapshot(String scope, String key) async {
    final rows = await (await _database).query(
      'snapshots',
      columns: ['payload'],
      where: 'scope = ? AND resource = ?',
      whereArgs: [scope, key],
    );
    return rows.isEmpty
        ? null
        : jsonDecode(rows.single['payload'] as String) as Values;
  }

  Future<void> putSnapshot(String scope, String key, Values data) async {
    await (await _database).insert('snapshots', {
      'scope': scope,
      'resource': key,
      'payload': jsonEncode(data),
    }, conflictAlgorithm: ConflictAlgorithm.replace);
  }

  Future<void> removeSnapshot(String scope, String key) async {
    await (await _database).delete(
      'snapshots',
      where: 'scope = ? AND resource = ?',
      whereArgs: [scope, key],
    );
  }

  Future<List<LocalDraft>> drafts(String scope) async {
    final rows = await (await _database).query(
      'local_drafts',
      columns: ['document'],
      where: 'scope = ?',
      whereArgs: [scope],
      orderBy: 'updated_at DESC, id',
    );
    return rows.map(_decodeDraft).toList();
  }

  Future<void> insertDraft(String scope, LocalDraft draft) async {
    await (await _database).insert('local_drafts', {
      'scope': scope,
      'id': draft.id,
      ..._draftColumns(draft),
    });
  }

  Future<void> saveDraft(
    String scope,
    LocalDraft draft, {
    String? envelope,
  }) async {
    final changed = await (await _database).update(
      'local_drafts',
      {
        ..._draftColumns(draft),
        'envelope': envelope,
        'queued_at': envelope == null
            ? null
            : DateTime.now().millisecondsSinceEpoch,
      },
      where: 'scope = ? AND id = ? AND status IN (?, ?)',
      whereArgs: [
        scope,
        draft.id,
        DraftStatus.draft.name,
        DraftStatus.rejected.name,
      ],
    );
    if (changed != 1) {
      throw const PpmsFailure('This draft is already queued or submitted.');
    }
  }

  Future<({LocalDraft draft, String envelope})?> nextQueued(
    String scope,
  ) async {
    final rows = await (await _database).query(
      'local_drafts',
      where: 'scope = ? AND status = ?',
      whereArgs: [scope, DraftStatus.queued.name],
      orderBy: 'queued_at, id',
      limit: 1,
    );
    if (rows.isEmpty) return null;
    final row = rows.single;
    return (draft: _decodeDraft(row), envelope: row['envelope'] as String);
  }

  Future<void> finishQueued(
    String scope,
    LocalDraft draft,
    String envelope,
  ) async {
    await (await _database).update(
      'local_drafts',
      {..._draftColumns(draft), 'envelope': null, 'queued_at': null},
      where: 'scope = ? AND id = ? AND status = ? AND envelope = ?',
      whereArgs: [scope, draft.id, DraftStatus.queued.name, envelope],
    );
  }

  static Values _draftColumns(LocalDraft draft) => {
    'status': draft.status.name,
    'document': jsonEncode(draft.toJson()),
    'updated_at': DateTime.now().millisecondsSinceEpoch,
  };

  static LocalDraft _decodeDraft(Values row) =>
      LocalDraft.fromJson(jsonDecode(row['document'] as String) as Values);
}
