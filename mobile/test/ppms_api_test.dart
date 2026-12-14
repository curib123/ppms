import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:ppms_mobile/ppms_api.dart';
import 'package:ppms_mobile/production_record.dart';

void main() {
  test('checks the server URL before sending credentials', () {
    expect(PpmsApi.validateServer('https://ppms.example.test/plant'), isNull);
    expect(PpmsApi.validateServer('http://10.0.2.2:8080/'), isNull);
    expect(PpmsApi.validateServer('http://192.168.1.5:8080/'), isNotNull);
    expect(PpmsApi.validateServer('https://user@ppms.example.test'), isNotNull);
    expect(
      PpmsApi.validateServer('https://ppms.example.test:99999'),
      isNotNull,
    );
  });

  test(
    'sends the PPMS credentials, bearer token and record grid parameters',
    () async {
      final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
      addTearDown(() => server.close(force: true));
      final requests =
          <(String, String, Map<String, String>, String?, String)>[];
      const record = {
        'id': '6261e0e6-6b1b-4d5c-b508-fec2796041be',
        'title': 'Egg preparation',
        'document_number': 'PPM-001',
        'production_date': '2026-12-14',
        'status': 'reversed',
        'revision': '2',
        'version': 3,
      };
      server.listen((request) async {
        requests.add((
          request.method,
          request.uri.path,
          request.uri.queryParameters,
          request.headers.value(HttpHeaders.authorizationHeader),
          await utf8.decoder.bind(request).join(),
        ));
        final data = switch (request.uri.path) {
          '/plant/api/v1/auth/login' => {'access_token': 'test-token'},
          '/plant/api/v1/records' => {
            'recordsFiltered': 26,
            'data': [record],
          },
          '/plant/api/v1/auth/logout' => null,
          _ => {...record, 'status': 'submitted', 'reversed_at': '2026-12-14'},
        };
        request.response.headers.contentType = ContentType.json;
        request.response.write(jsonEncode({'success': true, 'data': data}));
        await request.response.close();
      });

      final api = PpmsApi('http://127.0.0.1:${server.port}/plant/api/v1/');
      final session = await api.signIn(
        'operator@example.test',
        'test-password',
      );
      final page = await session.records(
        start: 25,
        length: 25,
        search: 'Egg & milk',
        status: RecordStatus.reversed,
      );
      expect(page.total, 26);
      expect(page.records.single.status, RecordStatus.reversed);
      final detail = await session.record(page.records.single.id);
      expect(detail.status, RecordStatus.reversed);
      await session.signOut();

      expect(requests.map((request) => (request.$1, request.$2)), [
        ('POST', '/plant/api/v1/auth/login'),
        ('GET', '/plant/api/v1/records'),
        ('GET', '/plant/api/v1/records/${detail.id}'),
        ('POST', '/plant/api/v1/auth/logout'),
      ]);
      expect(jsonDecode(requests.first.$5), {
        'email': 'operator@example.test',
        'password': 'test-password',
      });
      expect(requests.first.$4, isNull);
      expect(
        requests.skip(1).map((request) => request.$4),
        everyElement('Bearer test-token'),
      );
      expect(requests[1].$3, {
        'start': '25',
        'length': '25',
        'order[0][column]': '2',
        'order[0][dir]': 'desc',
        'search[value]': 'Egg & milk',
        'status': 'reversed',
      });
    },
  );

  test('does not follow a redirect from the sign-in endpoint', () async {
    final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    addTearDown(() => server.close(force: true));
    final paths = <String>[];
    server.listen((request) async {
      paths.add(request.uri.path);
      await request.drain<void>();
      request.response.statusCode = HttpStatus.temporaryRedirect;
      request.response.headers.set(HttpHeaders.locationHeader, '/redirect');
      await request.response.close();
    });

    final api = PpmsApi('http://127.0.0.1:${server.port}');
    await expectLater(
      api.signIn('operator@example.test', 'test-password'),
      throwsA(
        isA<PpmsApiException>().having(
          (error) => error.statusCode,
          'status',
          307,
        ),
      ),
    );
    expect(paths, ['/api/v1/auth/login']);
  });
}
