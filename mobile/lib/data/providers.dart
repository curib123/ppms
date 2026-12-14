import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../domain/repositories.dart';
import 'app_database.dart';
import 'auth_repository.dart';
import 'ppms_api.dart';
import 'production_repositories.dart';

final apiProvider = Provider<PpmsApi>((ref) {
  final api = PpmsApi();
  ref.onDispose(api.close);
  return api;
});

final databaseProvider = Provider<AppDatabase>((ref) {
  final db = AppDatabase();
  ref.onDispose(() => unawaited(db.close()));
  return db;
});

final authRepositoryProvider = Provider<AuthRepository>(
  (ref) => SecureAuthRepository(
    ref.watch(apiProvider),
    const FlutterSecureStorage(),
    connected: () => ref.read(connectionProvider.future),
  ),
);

final recordsRepositoryProvider = Provider<RecordsRepository>(
  (ref) => CachedRecordsRepository(
    ref.watch(apiProvider),
    ref.watch(databaseProvider),
  ),
);

final workspaceRepositoryProvider = Provider<WorkspaceRepository>(
  (ref) => LocalWorkspaceRepository(
    ref.watch(apiProvider),
    ref.watch(databaseProvider),
  ),
);

final connectionProvider = StreamProvider<bool>((ref) async* {
  final connectivity = Connectivity();
  bool connected(List<ConnectivityResult> values) =>
      values.any((value) => value != ConnectivityResult.none);
  yield connected(await connectivity.checkConnectivity());
  yield* connectivity.onConnectivityChanged.map(connected).distinct();
});
