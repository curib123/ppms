import 'dart:async';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:ppms_mobile/data/providers.dart';
import 'package:ppms_mobile/domain/production_record.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'auth_view_model.dart';

final recordsViewModelProvider = AsyncNotifierProvider.autoDispose
    .family<RecordsViewModel, RecordResult<RecordPage>, Session>(
      RecordsViewModel.new,
    );

class RecordsViewModel extends AsyncNotifier<RecordResult<RecordPage>> {
  RecordsViewModel(this.session);

  static const pageSize = 25;
  final Session session;
  RecordQuery _query = (
    start: 0,
    length: pageSize,
    search: '',
    status: RecordStatus.all,
  );
  RecordQuery get query => _query;
  int _request = 0;

  @override
  Future<RecordResult<RecordPage>> build() => _page(_query);

  Future<void> load({int? start, String? search, RecordStatus? status}) async {
    final request = ++_request;
    _query = (
      start: start ?? _query.start,
      length: pageSize,
      search: search ?? _query.search,
      status: status ?? _query.status,
    );
    state = const AsyncLoading();
    final result = await AsyncValue.guard(() => _page(_query));
    if (ref.mounted && request == _request) state = result;
  }

  Future<RecordResult<ProductionRecord>> detail(String id) => _authenticate(
    () => ref.read(recordsRepositoryProvider).detail(session, id),
  );

  Future<RecordResult<RecordPage>> _page(RecordQuery query) => _authenticate(
    () => ref.read(recordsRepositoryProvider).page(session, query),
  );

  Future<T> _authenticate<T>(Future<T> Function() operation) async {
    try {
      return await operation();
    } on PpmsFailure catch (error) {
      if (ref.mounted && error.status == 401) {
        unawaited(ref.read(authViewModelProvider.notifier).expire(session));
      }
      rethrow;
    }
  }
}
