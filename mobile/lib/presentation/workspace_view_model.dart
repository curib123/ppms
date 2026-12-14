import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:ppms_mobile/data/providers.dart';
import 'package:ppms_mobile/domain/offline_production.dart';
import 'package:ppms_mobile/domain/repositories.dart';
import 'package:ppms_mobile/domain/session.dart';


import 'auth_view_model.dart';

final workspaceViewModelProvider = AsyncNotifierProvider.autoDispose
    .family<WorkspaceViewModel, WorkspaceState, Session>(
      WorkspaceViewModel.new,
    );

class WorkspaceState {
  const WorkspaceState(this.data, {this.busy = false, this.message});

  final Workspace data;
  final bool busy;
  final String? message;
}

class WorkspaceViewModel extends AsyncNotifier<WorkspaceState> {
  WorkspaceViewModel(this.session);

  final Session session;
  bool _busy = false;
  WorkspaceRepository get _repository => ref.read(workspaceRepositoryProvider);
  bool get _active =>
      ref.mounted && identical(ref.read(authViewModelProvider).value, session);

  @override
  Future<WorkspaceState> build() async => WorkspaceState(
    await ref.watch(workspaceRepositoryProvider).read(session),
  );

  Future<void> prepare() => _run(() => _repository.prepare(session));

  Future<void> sync() =>
      _run(() => _repository.sync(session, isCurrent: () => _active));

  Future<LocalDraft> create(Worksheet worksheet) async {
    final pack = state.value?.data.pack;
    if (pack == null) {
      throw const PpmsFailure(
        'Prepare this device before starting a worksheet.',
      );
    }
    final draft = await _repository.create(session, pack, worksheet);
    await _refresh();
    return draft;
  }

  Future<void> save(LocalDraft draft, {required bool queue}) async {
    await _repository.save(session, draft, queue: queue);
    await _refresh();
    if (queue && _active && ref.read(connectionProvider).value == true) {
      unawaited(sync());
    }
  }

  Future<void> _run(Future<void> Function() operation) async {
    final current = state.value;
    if (current == null || _busy || !_active) return;
    _busy = true;
    state = AsyncData(WorkspaceState(current.data, busy: true));
    String? message;
    try {
      await operation();
    } on PpmsFailure catch (failure) {
      message = failure.message;
      if (_active && failure.status == 401) {
        await ref.read(authViewModelProvider.notifier).expire(session);
      }
    } catch (_) {
      message = 'Could not update the production workspace.';
    } finally {
      _busy = false;
      if (_active) await _refresh(message: message);
    }
  }

  Future<void> _refresh({String? message}) async {
    if (!_active) return;
    final snapshot = await AsyncValue.guard(
      () async => WorkspaceState(
        await _repository.read(session),
        busy: _busy,
        message: message,
      ),
    );
    if (_active) state = snapshot;
  }
}
