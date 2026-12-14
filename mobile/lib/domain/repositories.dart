import 'offline_production.dart';
import 'production_record.dart';
import 'session.dart';

abstract interface class AuthRepository {
  String? validateServer(String? value);
  Future<Session?> restore();
  Future<void> verify(Session session);
  Future<Session> signIn(String server, String email, String password);
  Future<void> revoke(Session session);
  Future<void> clear();
}

abstract interface class RecordsRepository {
  Future<RecordResult<RecordPage>> page(Session session, RecordQuery query);
  Future<RecordResult<ProductionRecord>> detail(Session session, String id);
}

abstract interface class WorkspaceRepository {
  Future<Workspace> read(Session session);
  Future<void> prepare(Session session);
  Future<LocalDraft> create(
    Session session,
    OfflinePack pack,
    Worksheet worksheet,
  );
  Future<void> save(Session session, LocalDraft draft, {required bool queue});
  Future<void> sync(Session session, {required bool Function() isCurrent});
}
