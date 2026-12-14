import 'dart:convert';
import 'package:ppms_mobile/domain/offline_production.dart';
import 'package:ppms_mobile/domain/production_record.dart';
import 'package:ppms_mobile/domain/repositories.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'package:uuid/uuid.dart';
import 'app_database.dart';
import 'ppms_api.dart';

class CachedRecordsRepository implements RecordsRepository {
  CachedRecordsRepository(this._api, this._db);

  final PpmsApi _api;
  final AppDatabase _db;

  @override
  Future<RecordResult<RecordPage>> page(
    Session session,
    RecordQuery query,
  ) => _load(
    session,
    'records:${jsonEncode([query.start, query.length, query.search, query.status.name])}',
    () => _api.records(session, query),
    RecordPage.fromJson,
  );

  @override
  Future<RecordResult<ProductionRecord>> detail(Session session, String id) =>
      _load(
        session,
        'record:$id',
        () => _api.object(
          session.server,
          ['records', id],
          token: session.token,
          query: {'include': 'worksheet'},
        ),
        ProductionRecord.fromJson,
      );

  Future<RecordResult<T>> _load<T>(
    Session session,
    String key,
    Future<Values> Function() remote,
    T Function(Values) decode,
  ) async {
    try {
      final json = await remote();
      final records = decode(json);
      await _db.putSnapshot(session.scope, key, json);
      return RecordResult(records);
    } on PpmsFailure catch (failure) {
      if (failure.status == 401 || failure.status == 403) {
        await _db.removeSnapshot(session.scope, key);
      }
      if (!failure.unavailable) rethrow;
      final cached = await _db.snapshot(session.scope, key);
      if (cached != null) return RecordResult(decode(cached), cached: true);
      throw const PpmsFailure(
        'These records are unavailable offline. Connect to PPMS to load them.',
        unavailable: true,
      );
    }
  }
}

class LocalWorkspaceRepository implements WorkspaceRepository {
  LocalWorkspaceRepository(this._api, this._db);

  static const _packKey = 'offline-pack';
  static const _uuid = Uuid();
  final PpmsApi _api;
  final AppDatabase _db;
  final Map<String, Future<void>> _syncing = {};

  @override
  Future<Workspace> read(Session session) async {
    final snapshot = await _db.snapshot(session.scope, _packKey);
    final drafts = await _db.drafts(session.scope);
    return Workspace(
      snapshot == null ? null : OfflinePack.fromJson(snapshot),
      drafts,
    );
  }

  @override
  Future<void> prepare(Session session) async {
    try {
      final data = await _api.object(session.server, [
        'production',
        'offline-pack',
      ], token: session.token);
      OfflinePack.fromJson(data);
      await _db.putSnapshot(session.scope, _packKey, data);
    } on PpmsFailure catch (failure) {
      if (failure.status == 403) {
        await _db.removeSnapshot(session.scope, _packKey);
      }
      rethrow;
    }
  }

  @override
  Future<LocalDraft> create(
    Session session,
    OfflinePack pack,
    Worksheet worksheet,
  ) async {
    final now = plantNow();
    final draft = LocalDraft(
      id: _uuid.v4(),
      owner: pack.owner,
      worksheet: worksheet,
      date: calendarDate(now),
      header: worksheetDefaults(worksheet.header, session.userId, now),
      tables: {
        for (final table in worksheet.tables)
          table.key: List.generate(
            table.minimum,
            (_) => worksheetDefaults(table.columns, session.userId, now),
          ),
      },
    );
    await _db.insertDraft(session.scope, draft);
    return draft;
  }

  @override
  Future<void> save(
    Session session,
    LocalDraft draft, {
    required bool queue,
  }) async {
    final typed = draft.withStatus(
      queue ? DraftStatus.queued : DraftStatus.draft,
    );
    final envelope = queue
        ? jsonEncode(typed.submission(_uuid.v4(), _uuid.v4()))
        : null;
    await _db.saveDraft(session.scope, typed, envelope: envelope);
  }

  @override
  Future<void> sync(Session session, {required bool Function() isCurrent}) =>
      _syncing.putIfAbsent(session.scope, () async {
        try {
          await _syncQueue(session, isCurrent);
        } finally {
          _syncing.remove(session.scope);
        }
      });

  Future<void> _syncQueue(Session session, bool Function() isCurrent) async {
    while (!session.expired && isCurrent()) {
      final operation = await _db.nextQueued(session.scope);
      if (operation == null || !isCurrent()) return;
      final (:draft, :envelope) = operation;
      try {
        final result = await _api.object(
          session.server,
          ['production', 'offline-replay'],
          method: 'POST',
          token: session.token,
          body: jsonDecode(envelope) as Values,
        );
        if (result['id'] != draft.id || result['status'] != 'submitted') {
          throw const PpmsFailure('PPMS could not confirm this submission.');
        }
        await _db.finishQueued(
          session.scope,
          draft.withStatus(DraftStatus.posted),
          envelope,
        );
      } on PpmsFailure catch (failure) {
        if (failure.status != 409 && failure.status != 422) rethrow;
        await _db.finishQueued(
          session.scope,
          draft.withStatus(DraftStatus.rejected, error: failure.message),
          envelope,
        );
      }
    }
  }
}
