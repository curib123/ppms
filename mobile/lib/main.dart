import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'data/providers.dart';
import 'domain/session.dart';
import 'presentation/auth_view_model.dart';
import 'presentation/draft_editor_screen.dart';
import 'presentation/records_screen.dart';
import 'presentation/sign_in_screen.dart';
import 'presentation/workspace_screen.dart';
import 'presentation/workspace_view_model.dart';

void main() => runApp(const ProviderScope(child: PpmsApp()));

final _routerProvider = Provider<GoRouter>((ref) {
  final changes = ValueNotifier<int>(0);

  ref.listen(authViewModelProvider, (_, _) => changes.value++);

  final router = GoRouter(
    initialLocation: '/workspace',
    refreshListenable: changes,
    redirect: (_, route) {
      final auth = ref.read(authViewModelProvider);
      final path = route.uri.path;
      if (auth.isLoading) return path == '/loading' ? null : '/loading';
      if (auth.value == null) return path == '/sign-in' ? null : '/sign-in';
      if (path == '/loading' || path == '/sign-in' || path == '/') {
        return '/workspace';
      }
      return null;
    },
    routes: [
      GoRoute(path: '/', redirect: (_, _) => '/workspace'),
      GoRoute(
        path: '/loading',
        builder: (_, _) =>
            const Scaffold(body: Center(child: CircularProgressIndicator())),
      ),
      GoRoute(
        path: '/sign-in',
        builder: (_, _) => SignInScreen(
          server: const String.fromEnvironment('PPMS_SERVER_URL'),
          validateServer: ref.read(authRepositoryProvider).validateServer,
          onSignIn: ref.read(authViewModelProvider.notifier).signIn,
        ),
      ),
      ShellRoute(
        builder: (_, route, content) => _PersonnelShell(
          records: route.uri.path == '/records',
          content: content,
        ),
        routes: [
          GoRoute(
            path: '/workspace',
            builder: (_, _) => Consumer(
              builder: (_, ref, _) {
                final session = ref.watch(authViewModelProvider).value;
                return session == null
                    ? const SizedBox.shrink()
                    : WorkspaceScreen(session: session);
              },
            ),
          ),
          GoRoute(
            path: '/records',
            builder: (_, _) => Consumer(
              builder: (_, ref, _) {
                final session = ref.watch(authViewModelProvider).value;
                return session == null
                    ? const SizedBox.shrink()
                    : RecordsScreen(session: session);
              },
            ),
          ),
        ],
      ),
      GoRoute(
        path: '/workspace/draft/:id',
        builder: (_, route) => Consumer(
          builder: (_, ref, _) {
            final session = ref.watch(authViewModelProvider).value;
            return session == null
                ? const SizedBox.shrink()
                : DraftEditorRoute(
                    session: session,
                    id: route.pathParameters['id']!,
                  );
          },
        ),
      ),
    ],
  );
  ref.onDispose(() {
    router.dispose();
    changes.dispose();
  });
  return router;
});

class PpmsApp extends ConsumerWidget {
  const PpmsApp({super.key});

  ThemeData _theme(Brightness brightness) => ThemeData(
    colorScheme: ColorScheme.fromSeed(
      seedColor: const Color(0xFF881337),
      brightness: brightness,
    ),
    inputDecorationTheme: const InputDecorationTheme(
      border: OutlineInputBorder(),
    ),
  );

  @override
  Widget build(BuildContext context, WidgetRef ref) => MaterialApp.router(
    title: 'PK-PPMTS Mobile',
    debugShowCheckedModeBanner: false,
    routerConfig: ref.watch(_routerProvider),
    theme: _theme(Brightness.light),
    darkTheme: _theme(Brightness.dark),
    builder: (context, child) => _SyncLifecycle(child: child!),
  );
}

class _SyncLifecycle extends ConsumerStatefulWidget {
  const _SyncLifecycle({required this.child});
  final Widget child;

  @override
  ConsumerState<_SyncLifecycle> createState() => _SyncLifecycleState();
}

class _SyncLifecycleState extends ConsumerState<_SyncLifecycle> {
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(onResume: _resume);
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  void _resume() {
    final session = ref.read(authViewModelProvider).value;
    if (session == null) return;
    if (session.expired) {
      unawaited(ref.read(authViewModelProvider.notifier).expire(session));
    } else {
      _sync(session);
    }
  }

  void _sync(Session session) {
    scheduleMicrotask(() {
      if (!mounted ||
          !identical(ref.read(authViewModelProvider).value, session) ||
          ref.read(connectionProvider).value != true) {
        return;
      }
      unawaited(ref.read(authViewModelProvider.notifier).verify(session));
      final provider = workspaceViewModelProvider(session);
      if ((ref.read(provider).value?.data.queued ?? 0) > 0) {
        unawaited(ref.read(provider.notifier).sync());
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    final session = ref.watch(authViewModelProvider).value;
    if (session != null) {
      ref.listen(connectionProvider, (previous, next) {
        if (previous?.value != true && next.value == true) _sync(session);
      });
      ref.listen(workspaceViewModelProvider(session), (previous, next) {
        if (previous?.value == null && next.value != null) _sync(session);
      });
    }
    return widget.child;
  }
}

class _PersonnelShell extends ConsumerWidget {
  const _PersonnelShell({required this.records, required this.content});
  final bool records;
  final Widget content;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final session = ref.watch(authViewModelProvider).value;
    return Scaffold(
      appBar: AppBar(
        title: Text(records ? 'Production records' : 'Production workspace'),
        actions: [
          PopupMenuButton<String>(
            tooltip: 'Account',
            onSelected: (_) async {
              try {
                await ref.read(authViewModelProvider.notifier).signOut();
              } catch (_) {
                if (context.mounted) {
                  ScaffoldMessenger.of(context).showSnackBar(
                    const SnackBar(
                      content: Text(
                        'Could not clear the session on this device.',
                      ),
                    ),
                  );
                }
              }
            },
            itemBuilder: (_) => [
              if (session != null)
                PopupMenuItem(enabled: false, child: Text(session.email)),
              const PopupMenuItem(value: 'sign-out', child: Text('Sign out')),
            ],
          ),
        ],
      ),
      body: SafeArea(child: content),
      bottomNavigationBar: NavigationBar(
        selectedIndex: records ? 1 : 0,
        onDestinationSelected: (index) =>
            context.go(index == 0 ? '/workspace' : '/records'),
        destinations: const [
          NavigationDestination(
            icon: Icon(Icons.edit_note),
            label: 'Workspace',
          ),
          NavigationDestination(
            icon: Icon(Icons.fact_check_outlined),
            label: 'Records',
          ),
        ],
      ),
    );
  }
}
