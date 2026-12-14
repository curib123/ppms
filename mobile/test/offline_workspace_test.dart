import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:ppms_mobile/data/app_database.dart';
import 'package:ppms_mobile/data/ppms_api.dart';
import 'package:ppms_mobile/data/production_repositories.dart';
import 'package:ppms_mobile/domain/offline_production.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

void main() {
  sqfliteFfiInit();

  test(
    'a queued worksheet survives restart and an uncertain server result',
    () async {
      final location = await Directory.systemTemp.createTemp('ppmts-outbox-');
      addTearDown(() => location.delete(recursive: true));
      final path = '${location.path}/workspace.db';
      final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
      addTearDown(() => server.close(force: true));
      final calls = <Values>[];
      var rejectNext = false;
      server.listen((request) async {
        request.response.headers.contentType = ContentType.json;
        if (request.method == 'GET') {
          request.response.write(jsonEncode({'success': true, 'data': _pack}));
        } else {
          final body =
              jsonDecode(await utf8.decoder.bind(request).join()) as Values;
          calls.add(body);
          if (calls.length == 1 || rejectNext) {
            request.response.statusCode = rejectNext ? 422 : 503;
            request.response.write(
              jsonEncode({
                'success': false,
                'message': 'Quantity is required.',
              }),
            );
          } else {
            request.response.write(
              jsonEncode({
                'success': true,
                'data': {
                  'id': (body['record'] as Values)['id'],
                  'status': 'submitted',
                },
              }),
            );
          }
        }
        await request.response.close();
      });

      final address = PpmsApi.normalizeServer(
        'http://127.0.0.1:${server.port}',
      );
      Session session(String account) => Session(
        server: address,
        userId: account,
        accountKey: account,
        email: '$account@example.test',
        token: 'test-token',
        expiresAt: DateTime.now().add(const Duration(hours: 1)),
      );
      final operator = session('operator');
      final api = PpmsApi();
      addTearDown(api.close);
      final db = AppDatabase(factory: databaseFactoryFfi, path: path);
      final first = LocalWorkspaceRepository(api, db);
      try {
        await first.prepare(operator);
        final pack = (await first.read(operator)).pack!;
        final draft = await first.create(operator, pack, pack.forms.single);
        await first.save(operator, draft, queue: true);
        await expectLater(
          first.sync(operator, isCurrent: () => true),
          throwsA(isA<PpmsFailure>()),
        );
        expect(
          (await first.read(operator)).drafts.single.status,
          DraftStatus.queued,
        );
        expect((await first.read(session('another-person'))).drafts, isEmpty);
        expect((await first.read(session('another-person'))).pack, isNull);
      } finally {
        await db.close();
      }

      final reopened = AppDatabase(factory: databaseFactoryFfi, path: path);
      addTearDown(reopened.close);
      final resumed = LocalWorkspaceRepository(api, reopened);
      expect((await resumed.read(operator)).queued, 1);
      await resumed.sync(operator, isCurrent: () => true);
      expect(calls[1], calls[0]);
      expect(
        (await resumed.read(operator)).drafts.single.status,
        DraftStatus.posted,
      );

      final pack = (await resumed.read(operator)).pack!;
      final needsCorrection = await resumed.create(
        operator,
        pack,
        pack.forms.single,
      );
      await resumed.save(operator, needsCorrection, queue: true);
      rejectNext = true;
      await resumed.sync(operator, isCurrent: () => true);
      final rejected = (await resumed.read(
        operator,
      )).drafts.singleWhere((item) => item.id == needsCorrection.id);
      expect(rejected.status, DraftStatus.rejected);
      expect(rejected.error, 'Quantity is required.');
      await resumed.save(operator, rejected, queue: true);
      rejectNext = false;
      await resumed.sync(operator, isCurrent: () => true);
      expect(
        calls.last['submit_operation_id'],
        isNot(calls[2]['submit_operation_id']),
      );
      expect((calls.last['record'] as Values)['id'], needsCorrection.id);
    },
  );
}

const _pack = {
  'owner': 'fixture-owner',
  'preparedAt': 1797206400000,
  'lookups': <String, dynamic>{},
  'forms': [
    {
      'id': 1,
      'title': 'Receipt',
      'document_number': 'TEST-1',
      'revision': 1,
      'header': <dynamic>[],
      'tables': <dynamic>[],
    },
  ],
};
