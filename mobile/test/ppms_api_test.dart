import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:ppms_mobile/data/ppms_api.dart';
import 'package:ppms_mobile/domain/production_record.dart';
import 'package:ppms_mobile/domain/session.dart';

void main() {
  test('checks the server URL before sending credentials', () {
    expect(PpmsApi.validateServer('https://ppms.example.test/plant'), isNull);
    expect(PpmsApi.validateServer('http://10.0.2.2:8080/'), isNull);
    expect(PpmsApi.validateServer('http://192.168.1.5:8080/'), isNull);
    expect(PpmsApi.validateServer('http://172.16.1.5:8080/'), isNull);
    expect(PpmsApi.validateServer('http://172.32.1.5:8080/'), isNotNull);
    expect(PpmsApi.validateServer('http://ppms.example.test/'), isNotNull);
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
          _ => {
            ...record,
            'status': 'submitted',
            'reversed_at': '2026-12-14',
            'header': [],
            'tables': {
              'inputs': [
                {'amount': '2.50', 'checked': false, 'skip': null},
              ],
            },
            'summary': {'total': 0},
            'worksheet': {
              'header': [],
              'tables': [
                {
                  'key': 'inputs',
                  'label': 'Raw materials',
                  'columns': [
                    {'key': 'amount', 'label': 'Quantity', 'unit': 'kg'},
                    {'key': 'checked', 'label': 'Inspected'},
                  ],
                },
              ],
              'summary': [
                {'key': 'total', 'label': 'Total', 'unit': 'kg'},
              ],
            },
          },
        };
        request.response.headers.contentType = ContentType.json;
        request.response.write(jsonEncode({'success': true, 'data': data}));
        await request.response.close();
      });

      final api = PpmsApi();
      addTearDown(api.close);
      final address = PpmsApi.normalizeServer(
        'http://127.0.0.1:${server.port}/plant/api/v1/',
      );
      final identity = await api.login(
        address,
        'operator@example.test',
        'test-password',
      );
      final session = Session(
        server: address,
        userId: '1',
        accountKey: 'account',
        email: 'operator@example.test',
        token: identity['access_token'] as String,
        expiresAt: DateTime.now().add(const Duration(hours: 1)),
      );
      final page = RecordPage.fromJson(
        await api.records(session, (
          start: 25,
          length: 25,
          search: 'Egg & milk',
          status: RecordStatus.reversed,
        )),
      );
      expect(page.total, 26);
      expect(page.records.single.status, RecordStatus.reversed);
      final detail = ProductionRecord.fromJson(
        await api.object(address, [
          'records',
          page.records.single.id,
        ], token: session.token),
      );
      expect(detail.status, RecordStatus.reversed);
      expect(detail.sections.map((section) => section.title), [
        'Raw materials',
        'Summary',
      ]);
      expect(detail.sections.first.rows.single, [
        (label: 'Quantity', value: '2.50', unit: 'kg'),
        (label: 'Inspected', value: 'No', unit: null),
      ]);
      expect(detail.sections.last.rows.single.single.value, '0');
      expect(
        ProductionRecord.fromJson(detail.toJson()).sections.first.rows,
        detail.sections.first.rows,
      );
      await api.logout(address, session.token);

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

    final api = PpmsApi();
    addTearDown(api.close);
    final address = PpmsApi.normalizeServer('http://127.0.0.1:${server.port}');
    await expectLater(
      api.login(address, 'operator@example.test', 'test-password'),
      throwsA(
        isA<PpmsFailure>().having((error) => error.status, 'status', 307),
      ),
    );
    expect(paths, ['/api/v1/auth/login']);
  });
}
