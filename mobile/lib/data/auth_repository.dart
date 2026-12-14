import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../domain/repositories.dart';
import '../domain/session.dart';
import 'ppms_api.dart';

class SecureAuthRepository implements AuthRepository {
  SecureAuthRepository(this._api, this._storage, {required this._connected});

  static const _storageKey = 'ppmts_personnel_session_v1';
  final PpmsApi _api;
  final FlutterSecureStorage _storage;
  final Future<bool> Function() _connected;

  @override
  String? validateServer(String? value) => PpmsApi.validateServer(value);

  @override
  Future<Session?> restore() async {
    final raw = await _storage.read(key: _storageKey);
    if (raw == null) return null;
    final Session session;
    try {
      final saved = jsonDecode(raw) as Map<String, dynamic>;
      session = Session(
        server: PpmsApi.normalizeServer(saved['server'] as String),
        accountKey: saved['accountKey'] as String,
        userId: saved['userId'] as String,
        email: saved['email'] as String,
        token: saved['token'] as String,
        expiresAt: DateTime.parse(saved['expiresAt'] as String),
      );
    } on FormatException {
      await clear();
      return null;
    } on TypeError {
      await clear();
      return null;
    }
    if (session.expired) {
      await clear();
      return null;
    }
    if (!await _connected()) return session;

    try {
      final identity = await _api.profile(session.server, session.token);
      _requirePersonnel(identity);
      if (identity['account_key'] != session.accountKey) {
        await clear();
        return null;
      }
    } on PpmsFailure catch (failure) {
      if (failure.unavailable && !session.expired) return session;
      if (failure.status == 401 || failure.status == 403 || session.expired) {
        await clear();
        return null;
      }
      rethrow;
    }
    return session;
  }

  @override
  Future<Session> signIn(String server, String email, String password) async {
    final address = PpmsApi.normalizeServer(server);
    final issued = DateTime.now().toUtc();
    final login = await _api.login(address, email, password);
    final token = login['access_token'];
    final seconds = login['expires_in'];
    if (token is! String || token.isEmpty || seconds is! int || seconds <= 0) {
      throw const PpmsFailure('The server did not return a valid session.');
    }

    try {
      final identity = await _api.profile(address, token);
      _requirePersonnel(identity);
      final accountKey = identity['account_key'];
      final userId = identity['id'];
      if (accountKey is! String || accountKey.isEmpty || userId == null) {
        throw const PpmsFailure(
          'The PPMS server must support mobile personnel sign-in.',
        );
      }
      final session = Session(
        server: address,
        accountKey: accountKey,
        userId: '$userId',
        email: email,
        token: token,
        expiresAt: issued.add(Duration(seconds: seconds)),
      );
      await _storage.write(
        key: _storageKey,
        value: jsonEncode({
          'server': session.server,
          'accountKey': session.accountKey,
          'userId': session.userId,
          'email': session.email,
          'token': session.token,
          'expiresAt': session.expiresAt.toIso8601String(),
        }),
      );
      return session;
    } catch (_) {
      try {
        await _api.logout(address, token);
      } on PpmsFailure {
        // The rejected session was never saved on this device.
      }
      rethrow;
    }
  }

  static void _requirePersonnel(Map<String, dynamic> identity) {
    final groups = identity['groups'];
    if (groups is! List || !groups.contains('personnel')) {
      throw const PpmsFailure(
        'Sign in with a Production Personnel account.',
        status: 403,
      );
    }
  }

  @override
  Future<void> revoke(Session session) =>
      _api.logout(session.server, session.token);

  @override
  Future<void> clear() => _storage.delete(key: _storageKey);
}
