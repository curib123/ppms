import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:ppms_mobile/domain/production_record.dart';
import 'package:ppms_mobile/domain/session.dart';

class PpmsApi {
  PpmsApi({Dio? dio})
    : _dio =
          dio ??
          Dio(
            BaseOptions(
              connectTimeout: const Duration(seconds: 12),
              sendTimeout: const Duration(seconds: 15),
              receiveTimeout: const Duration(seconds: 20),
            ),
          );

  final Dio _dio;

  void close() => _dio.close(force: true);

  static String? validateServer(String? value) {
    try {
      normalizeServer(value ?? '');
      return null;
    } on FormatException catch (error) {
      return error.message;
    }
  }

  static String normalizeServer(String value) {
    final uri = Uri.tryParse(value.trim());

    if (uri == null ||
        !uri.hasAuthority ||
        uri.host.isEmpty ||
        uri.authority.contains('@') ||
        uri.hasQuery ||
        uri.hasFragment ||
        uri.port == 0 ||
        uri.port > 65535) {
      throw const FormatException('Enter the PPMS server URL.');
    }

    final debugHttp =
        kDebugMode && uri.scheme == 'http' && _isDevelopmentHost(uri.host);
    if (uri.scheme != 'https' && !debugHttp) {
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

    return uri.replace(pathSegments: segments).toString();
  }

  static bool _isDevelopmentHost(String host) {
    if (host == 'localhost' || host == '::1') return true;
    final address = InternetAddress.tryParse(host);
    if (address == null || address.type != InternetAddressType.IPv4) {
      return false;
    }
    final bytes = address.rawAddress;
    return bytes[0] == 127 ||
        bytes[0] == 10 ||
        (bytes[0] == 172 && bytes[1] >= 16 && bytes[1] <= 31) ||
        (bytes[0] == 192 && bytes[1] == 168);
  }

  Future<Map<String, dynamic>> login(
    String server,
    String email,
    String password,
  ) => object(
    server,
    ['auth', 'login'],
    method: 'POST',
    body: {'email': email, 'password': password},
  );

  Future<Map<String, dynamic>> profile(String server, String token) =>
      object(server, ['auth', 'me'], token: token);

  Future<void> logout(String server, String token) async {
    try {
      await _request(server, ['auth', 'logout'], method: 'POST', token: token);
    } on PpmsFailure catch (error) {
      if (error.status != 401) rethrow;
    }
  }

  Future<Map<String, dynamic>> records(Session session, RecordQuery query) =>
      object(
        session.server,
        ['records'],
        token: session.token,
        query: {
          'start': '${query.start}',
          'length': '${query.length}',
          'order[0][column]': '2',
          'order[0][dir]': 'desc',
          if (query.search.isNotEmpty) 'search[value]': query.search,
          if (query.status != RecordStatus.all) 'status': query.status.name,
        },
      );

  Future<Map<String, dynamic>> object(
    String server,
    List<String> path, {
    String method = 'GET',
    String? token,
    Map<String, String>? query,
    Map<String, dynamic>? body,
  }) async {
    final data = await _request(
      server,
      path,
      method: method,
      token: token,
      query: query,
      body: body,
    );
    if (data is! Map<String, dynamic>) {
      throw const PpmsFailure('The server returned unexpected data.');
    }
    return data;
  }

  Future<Object?> _request(
    String server,
    List<String> path, {
    required String method,
    String? token,
    Map<String, String>? query,
    Map<String, dynamic>? body,
  }) async {
    final base = Uri.parse(normalizeServer(server));
    final url = base.replace(
      pathSegments: [...base.pathSegments, ...path],
      queryParameters: query,
    );
    final Response<dynamic> response;
    try {
      response = await _dio.requestUri(
        url,
        data: body,
        options: Options(
          method: method,
          followRedirects: false,
          validateStatus: (_) => true,
          contentType: body == null ? null : Headers.jsonContentType,
          headers: {
            'Accept': Headers.jsonContentType,
            if (token != null) 'Authorization': 'Bearer $token',
          },
        ),
      );
    } on DioException catch (error) {
      throw switch (error.type) {
        DioExceptionType.connectionTimeout ||
        DioExceptionType.receiveTimeout ||
        DioExceptionType.sendTimeout => const PpmsFailure(
          'The server took too long to respond.',
          unavailable: true,
        ),
        DioExceptionType.badCertificate => const PpmsFailure(
          'The server’s HTTPS certificate could not be verified.',
        ),
        DioExceptionType.connectionError => const PpmsFailure(
          'Could not connect to the PPMS server.',
          unavailable: true,
        ),
        _ => const PpmsFailure('Could not read the PPMS server response.'),
      };
    }

    final status = response.statusCode ?? 0;
    final data = response.data;
    if (status < 200 || status >= 300) {
      final reason = data is Map<String, dynamic> && data['message'] is String
          ? data['message'] as String
          : null;
      final message = switch (status) {
        401 when token == null => 'Invalid email or password.',
        401 => 'Your session ended. Sign in again.',
        403 => reason ?? 'You do not have access to this information.',
        404 => 'The PPMS address or requested resource could not be found.',
        409 || 422 => reason ?? 'The server rejected the record.',
        429 => 'Too many requests. Try again later.',
        >= 300 && < 400 => 'Use the server’s final PPMS URL.',
        _ => 'The PPMS server could not complete the request ($status).',
      };
      throw PpmsFailure(message, status: status, unavailable: status >= 500);
    }
    if (data is! Map<String, dynamic> || data['success'] != true) {
      throw const PpmsFailure('The server returned an invalid response.');
    }
    return data['data'];
  }
}
