import 'dart:async';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:ppms_mobile/data/providers.dart';
import 'package:ppms_mobile/domain/repositories.dart';
import 'package:ppms_mobile/domain/session.dart';

final authViewModelProvider = AsyncNotifierProvider<AuthViewModel, Session?>(
  AuthViewModel.new,
);

class AuthViewModel extends AsyncNotifier<Session?> {
  Timer? _expiry;
  Future<void>? _ending;
  final Set<Session> _verifying = {};
  AuthRepository get _repository => ref.read(authRepositoryProvider);

  @override
  Future<Session?> build() async {
    ref.onDispose(() => _expiry?.cancel());
    final saved = await ref.watch(authRepositoryProvider).restore();
    if (saved != null && ref.mounted) _schedule(saved);
    return saved;
  }

  Future<void> signIn(String server, String email, String password) async {
    await _ending;
    final session = await _repository.signIn(server, email, password);
    if (!ref.mounted) return;
    _schedule(session);
    state = AsyncData(session);
  }

  Future<void> signOut() async {
    final session = state.value;
    if (session != null) await _end(session, revoke: true);
  }

  Future<void> expire(Session session) => _end(session, revoke: false);

  Future<void> verify(Session session) async {
    if (!identical(state.value, session) || !_verifying.add(session)) return;
    try {
      await _repository.verify(session);
    } on PpmsFailure catch (failure) {
      if (ref.mounted && (failure.status == 401 || failure.status == 403)) {
        await expire(session);
      }
    } finally {
      _verifying.remove(session);
    }
  }

  void _schedule(Session session) {
    _expiry?.cancel();
    _expiry = Timer(
      session.expiresAt.difference(DateTime.now()),
      () => unawaited(expire(session)),
    );
  }

  Future<void> _end(Session session, {required bool revoke}) async {
    if (!identical(state.value, session)) return;
    if (_ending case final current?) return current;
    final repository = _repository;
    final ending = repository.clear();
    _ending = ending;
    if (!revoke) state = const AsyncData(null);
    try {
      await ending;
      _expiry?.cancel();
      if (ref.mounted) state = const AsyncData(null);
    } finally {
      if (identical(_ending, ending)) _ending = null;
    }
    if (revoke) {
      try {
        await repository.revoke(session);
      } on PpmsFailure {
        // The local session is cleared even if the server is unreachable.
      }
    }
  }
}
