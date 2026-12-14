import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart';

import 'production_record.dart';

class PpmsApiException implements Exception {
  const PpmsApiException(this.message, {this.statusCode});

  final String message;
  final int? statusCode;
}

class PpmsApi {
  PpmsApi(String serverAddress) : _server = _parseServer(serverAddress);

  static const _timeout = Duration(seconds: 15);
  final Uri _server;

  static String? validateServer(String? address) {
    try {
      _parseServer(address ?? '');
      return null;
    } on FormatException catch (error) {
      return error.message;
    }
  }

  static Uri _parseServer(String address) {
    final uri = Uri.tryParse(address.trim());
    if (uri == null ||
        !uri.hasAuthority ||
        uri.host.isEmpty ||
        uri.authority.contains('@') ||
        uri.hasQuery ||
        uri.hasFragment ||
        uri.port > 65535 ||
        uri.port == 0) {
      throw const FormatException('Enter the PPMS server URL.');
    }

    final localDebugServer =
        kDebugMode &&
        uri.scheme == 'http' &&
        const {'localhost', '127.0.0.1', '::1', '10.0.2.2'}.contains(uri.host);
    if (uri.scheme != 'https' && !localDebugServer) {
      throw const FormatException('Use an HTTPS server URL.');
    }

    final segments = [...uri.pathSegments];
    while (segments.isNotEmpty && segments.last.isEmpty) {
      segments.removeLast();
    }
    if (segments.length < 2 ||
        segments[segments.length - 2] != 'api' ||
        segments.last != 'v1') {
      segments.addAll(['api', 'v1']);
    }
    return uri.replace(pathSegments: segments);
  }

  Future<PpmsSession> signIn(String email, String password) async {
    final response = await _request(
      'POST',
      ['auth', 'login'],
      body: {'email': email, 'password': password},
    );
    final data = response['data'];
    if (data is! Map<String, dynamic> ||
        data['access_token'] is! String ||
        (data['access_token'] as String).isEmpty) {
      throw const PpmsApiException('The server did not return a session.');
    }
    return PpmsSession._(this, data['access_token'] as String, email);
  }

  Future<Map<String, dynamic>> _request(
    String method,
    List<String> path, {
    String? token,
    Map<String, String>? query,
    Map<String, String>? body,
  }) async {
    final target = _server.replace(
      pathSegments: [..._server.pathSegments, ...path],
      queryParameters: query,
    );
    final client = HttpClient()..connectionTimeout = _timeout;
    try {
      return await _send(client, method, target, token, body).timeout(_timeout);
    } on TimeoutException {
      throw const PpmsApiException('The server took too long to respond.');
    } on HandshakeException {
      throw const PpmsApiException(
        'The server’s HTTPS certificate could not be verified.',
      );
    } on IOException {
      throw const PpmsApiException('Could not connect to the PPMS server.');
    } on FormatException {
      throw const PpmsApiException('The server returned an invalid response.');
    } finally {
      client.close(force: true);
    }
  }

  Future<Map<String, dynamic>> _send(
    HttpClient client,
    String method,
    Uri target,
    String? token,
    Map<String, String>? body,
  ) async {
    final request = await client.openUrl(method, target);
    request.followRedirects = false;
    request.headers.set(HttpHeaders.acceptHeader, 'application/json');
    if (token != null) {
      request.headers.set(HttpHeaders.authorizationHeader, 'Bearer $token');
    }
    if (body != null) {
      request.headers.contentType = ContentType.json;
      request.add(utf8.encode(jsonEncode(body)));
    } else if (method == 'POST') {
      request.contentLength = 0;
    }

    final response = await request.close();
    final status = response.statusCode;
    if (status < 200 || status >= 300) {
      final message = switch (status) {
        401 when token == null => 'Invalid email or password.',
        401 => 'Your session ended. Sign in again.',
        403 => 'You do not have access to this information.',
        404 => 'The PPMS address or requested resource could not be found.',
        429 => 'Too many requests. Try again later.',
        >= 300 && < 400 => 'Use the server’s final PPMS URL.',
        _ => 'The PPMS server could not complete the request ($status).',
      };
      throw PpmsApiException(message, statusCode: status);
    }

    final payload = jsonDecode(await utf8.decoder.bind(response).join());
    if (payload is! Map<String, dynamic> || payload['success'] != true) {
      throw const FormatException('Invalid PPMS response envelope.');
    }
    return payload;
  }
}

class PpmsSession {
  PpmsSession._(this._api, this._token, this.email);

  final PpmsApi _api;
  final String _token;
  final String email;

  Future<RecordPage> records({
    required int start,
    required int length,
    required String search,
    required RecordStatus status,
  }) async {
    final result = await _api._request(
      'GET',
      ['records'],
      token: _token,
      query: {
        'start': '$start',
        'length': '$length',
        'order[0][column]': '2',
        'order[0][dir]': 'desc',
        if (search.isNotEmpty) 'search[value]': search,
        if (status != RecordStatus.all) 'status': status.name,
      },
    );
    return _readRecordResponse(result, RecordPage.fromJson);
  }

  Future<ProductionRecord> record(String id) async {
    final result = await _api._request('GET', ['records', id], token: _token);
    return _readRecordResponse(result, ProductionRecord.fromJson);
  }

  T _readRecordResponse<T>(
    Map<String, dynamic> envelope,
    T Function(Map<String, dynamic>) parse,
  ) {
    try {
      return parse(envelope['data'] as Map<String, dynamic>);
    } on TypeError {
      throw const PpmsApiException(
        'The server returned unexpected record data.',
      );
    } on ArgumentError {
      throw const PpmsApiException(
        'The server returned unexpected record data.',
      );
    }
  }

  Future<void> signOut() async {
    try {
      await _api._request('POST', ['auth', 'logout'], token: _token);
    } on PpmsApiException catch (error) {
      if (error.statusCode != 401) rethrow;
    }
  }
}
