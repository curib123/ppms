import 'package:flutter/material.dart';

import 'ppms_api.dart';
import 'records_screen.dart';
import 'sign_in_screen.dart';

void main() => runApp(const PpmsApp());

class PpmsApp extends StatefulWidget {
  const PpmsApp({super.key});

  @override
  State<PpmsApp> createState() => _PpmsAppState();
}

class _PpmsAppState extends State<PpmsApp> {
  static const _accent = Color(0xFFAE182F);
  final _messenger = GlobalKey<ScaffoldMessengerState>();
  final _navigator = GlobalKey<NavigatorState>();
  PpmsSession? _session;
  String _server = const String.fromEnvironment('PPMS_SERVER_URL');

  Future<void> _signIn(String server, String email, String password) async {
    final session = await PpmsApi(server).signIn(email, password);
    if (!mounted) return;
    setState(() {
      _server = server;
      _session = session;
    });
  }

  Future<void> _signOut() async {
    final session = _session;
    setState(() => _session = null);
    try {
      await session?.signOut();
    } on PpmsApiException {
      if (mounted && _session == null) {
        _messenger.currentState?.showSnackBar(
          const SnackBar(
            content: Text(
              'Signed out on this device. The server could not confirm sign-out.',
            ),
          ),
        );
      }
    }
  }

  void _expireSession(PpmsSession session) {
    if (!identical(_session, session)) return;
    _navigator.currentState?.popUntil((route) => route.isFirst);
    setState(() => _session = null);
    _messenger.currentState?.showSnackBar(
      const SnackBar(content: Text('Your session ended. Sign in again.')),
    );
  }

  ThemeData _theme(Brightness brightness) => ThemeData(
    colorScheme: ColorScheme.fromSeed(
      seedColor: _accent,
      brightness: brightness,
    ),
    inputDecorationTheme: const InputDecorationTheme(
      border: OutlineInputBorder(),
    ),
  );

  @override
  Widget build(BuildContext context) {
    final session = _session;
    return MaterialApp(
      title: 'PPMS Mobile',
      debugShowCheckedModeBanner: false,
      scaffoldMessengerKey: _messenger,
      navigatorKey: _navigator,
      theme: _theme(Brightness.light),
      darkTheme: _theme(Brightness.dark),
      home: session == null
          ? SignInScreen(server: _server, onSignIn: _signIn)
          : RecordsScreen(
              session: session,
              onSignOut: _signOut,
              onSessionExpired: () => _expireSession(session),
            ),
    );
  }
}
