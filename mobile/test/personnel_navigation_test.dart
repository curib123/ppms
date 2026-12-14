import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:ppms_mobile/data/providers.dart';
import 'package:ppms_mobile/domain/offline_production.dart';
import 'package:ppms_mobile/domain/repositories.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'package:ppms_mobile/main.dart';

void main() {
  testWidgets(
    'an active saved session opens the workspace with no connection',
    (tester) async {
      final session = Session(
        server: 'https://ppms.example.test',
        accountKey: 'fixture',
        userId: '42',
        email: 'operator@example.test',
        token: 'fixture-token',
        expiresAt: DateTime.now().add(const Duration(hours: 1)),
      );
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            authRepositoryProvider.overrideWithValue(_Auth(saved: session)),
            workspaceRepositoryProvider.overrideWithValue(_Workspace()),
            connectionProvider.overrideWith((ref) => Stream.value(false)),
          ],
          child: const PpmsApp(),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('Production workspace'), findsOneWidget);
      expect(
        find.text('Offline. Saved worksheets are available.'),
        findsOneWidget,
      );
    },
  );

  testWidgets(
    'the workspace follows the personnel sign-in and sign-out state',
    (tester) async {
      final auth = _Auth();
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            authRepositoryProvider.overrideWithValue(auth),
            workspaceRepositoryProvider.overrideWithValue(_Workspace()),
            connectionProvider.overrideWith((ref) => Stream.value(false)),
          ],
          child: const PpmsApp(),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('Production workspace'), findsNothing);
      final fields = find.byType(TextFormField);
      await tester.enterText(fields.at(0), 'https://ppms.example.test');
      await tester.enterText(fields.at(1), 'operator@example.test');
      await tester.enterText(fields.at(2), 'sample-password');
      final signIn = find.widgetWithText(FilledButton, 'Sign in');
      await tester.ensureVisible(signIn);
      await tester.tap(signIn);
      await tester.pumpAndSettle();
      expect(find.text('Production workspace'), findsOneWidget);
      expect(find.text('Prepare this device'), findsOneWidget);

      await tester.tap(find.byTooltip('Account'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Sign out'));
      await tester.pumpAndSettle();
      expect(signIn, findsOneWidget);
      expect(auth.cleared, isTrue);
      expect(auth.revoked, isTrue);
    },
  );

  testWidgets('leaving a worksheet asks before discarding unsaved text', (
    tester,
  ) async {
    final session = Session(
      server: 'https://ppms.example.test',
      accountKey: 'fixture',
      userId: '42',
      email: 'operator@example.test',
      token: 'fixture-token',
      expiresAt: DateTime.now().add(const Duration(hours: 1)),
    );
    final workspace = _Workspace(
      draft: LocalDraft(
        id: 'fixture-draft',
        owner: 'fixture',
        worksheet: Worksheet.fromJson({
          'id': 1,
          'title': 'Receipt worksheet',
          'document_number': 'PPM-001',
          'revision': 1,
          'header': [
            {'key': 'notes', 'label': 'Notes', 'type': 'text'},
          ],
          'tables': [],
        }),
        date: '2026-12-14',
        header: {'notes': 'Last saved entry'},
        tables: {},
      ),
    );
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          authRepositoryProvider.overrideWithValue(_Auth(saved: session)),
          workspaceRepositoryProvider.overrideWithValue(workspace),
          connectionProvider.overrideWith((ref) => Stream.value(false)),
        ],
        child: const PpmsApp(),
      ),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.text('Receipt worksheet'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField), 'New entry');
    await tester.pump();
    final back = find.byType(BackButton);
    await tester.tap(back);
    await tester.pumpAndSettle();
    expect(find.text('Discard unsaved changes?'), findsOneWidget);
    await tester.tap(find.text('Keep editing'));
    await tester.pumpAndSettle();
    expect(find.text('New entry'), findsOneWidget);

    await tester.tap(back);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Discard changes'));
    await tester.pumpAndSettle();
    expect(find.text('Production workspace'), findsOneWidget);
    await tester.tap(find.text('Receipt worksheet'));
    await tester.pumpAndSettle();
    expect(find.text('Last saved entry'), findsOneWidget);

    await tester.enterText(find.byType(TextFormField), 'Saved replacement');
    await tester.pump();
    await tester.tap(find.text('Save draft'));
    await tester.pumpAndSettle();
    expect(find.text('Production workspace'), findsOneWidget);
    await tester.tap(find.text('Receipt worksheet'));
    await tester.pumpAndSettle();
    expect(find.text('Saved replacement'), findsOneWidget);
  });
}

class _Auth implements AuthRepository {
  _Auth({this.saved});

  final Session? saved;
  var cleared = false;
  var revoked = false;

  @override
  String? validateServer(String? value) => null;

  @override
  Future<Session?> restore() async => saved;

  @override
  Future<void> verify(Session session) async {}

  @override
  Future<Session> signIn(String server, String email, String password) async =>
      Session(
        server: server,
        accountKey: 'fixture',
        userId: '42',
        email: email,
        token: 'fixture-token',
        expiresAt: DateTime.now().add(const Duration(hours: 1)),
      );

  @override
  Future<void> clear() async => cleared = true;

  @override
  Future<void> revoke(Session session) async => revoked = true;
}

class _Workspace implements WorkspaceRepository {
  _Workspace({this.draft});

  LocalDraft? draft;

  @override
  Future<Workspace> read(Session session) async => Workspace(null, [?draft]);

  @override
  Future<void> prepare(Session session) async => throw UnimplementedError();

  @override
  Future<LocalDraft> create(
    Session session,
    OfflinePack pack,
    Worksheet worksheet,
  ) async => throw UnimplementedError();

  @override
  Future<void> save(
    Session session,
    LocalDraft draft, {
    required bool queue,
  }) async {
    this.draft = draft.withStatus(
      queue ? DraftStatus.queued : DraftStatus.draft,
    );
  }

  @override
  Future<void> sync(
    Session session, {
    required bool Function() isCurrent,
  }) async => throw UnimplementedError();
}
