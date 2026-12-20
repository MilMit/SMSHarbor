import 'dart:convert';
import 'dart:io';

class ServerProfile {
  final String name;
  final String baseUrl;
  final String apiKey;
  final bool isLocalLan;

  const ServerProfile({
    required this.name,
    required this.baseUrl,
    required this.apiKey,
    this.isLocalLan = false,
  });
}

class SMSHarborApiClient {
  final ServerProfile profile;

  SMSHarborApiClient(this.profile);

  Future<Map<String, dynamic>> getStatistics() => _req('GET', '/api/v1/statistics');
  Future<Map<String, dynamic>> listDevices() => _req('GET', '/api/v1/devices');
  Future<Map<String, dynamic>> listMessages() => _req('GET', '/api/v1/messages');
  Future<Map<String, dynamic>> listConversations() => _req('GET', '/api/v1/conversations');
  Future<Map<String, dynamic>> listTemplates() => _req('GET', '/api/v1/templates');

  Future<Map<String, dynamic>> sendSms({
    required String recipient,
    required String body,
    required String idempotencyKey,
    String? deviceId,
    String? simId,
  }) {
    return _req(
      'POST',
      '/api/v1/messages',
      body: {
        'recipient': recipient,
        'body': body,
        'transport': 'sms',
        if (deviceId != null) 'device_id': deviceId,
        if (simId != null) 'sim_id': simId,
      },
      extraHeaders: {'Idempotency-Key': idempotencyKey},
    );
  }

  Future<Map<String, dynamic>> _req(
    String method,
    String path, {
    Map<String, dynamic>? body,
    Map<String, String>? extraHeaders,
  }) async {
    final client = HttpClient();
    try {
      final uri = Uri.parse('${profile.baseUrl.replaceAll(RegExp(r"/+$"), "")}$path');
      final req = await client.openUrl(method, uri);
      req.headers.set('Authorization', 'Bearer ${profile.apiKey}');
      req.headers.set('Content-Type', 'application/json; charset=utf-8');
      extraHeaders?.forEach((k, v) => req.headers.set(k, v));
      if (body != null) {
        req.write(jsonEncode(body));
      }
      final res = await req.close();
      final text = await res.transform(utf8.decoder).join();
      return jsonDecode(text) as Map<String, dynamic>;
    } finally {
      client.close();
    }
  }
}
