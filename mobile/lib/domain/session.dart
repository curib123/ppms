class Session {
  const Session({
    required this.server,
    required this.accountKey,
    required this.userId,
    required this.email,
    required this.token,
    required this.expiresAt,
  });

  final String server;
  final String accountKey;
  final String userId;
  final String email;
  final String token;
  final DateTime expiresAt;

  String get scope => '$server|$accountKey';
  bool get expired => !expiresAt.isAfter(DateTime.now());
}

class PpmsFailure implements Exception {
  const PpmsFailure(this.message, {this.status, this.unavailable = false});

  final String message;
  final int? status;
  final bool unavailable;

  @override
  String toString() => message;
}
