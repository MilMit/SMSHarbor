import 'dart:convert';
import 'dart:io';

class SMSHarborClient {
  final String baseUrl;
  final String apiKey;

  SMSHarborClient(String baseUrl, this.apiKey)
      : baseUrl = baseUrl.replaceAll(RegExp(r'/+$'), '');

  Future<Map<String, dynamic>> health() async {
    final client = HttpClient();
    try {
      final req = await client.getUrl(Uri.parse('$baseUrl/api/v1/health'));
      final res = await req.close();
      final body = await res.transform(utf8.decoder).join();
      return jsonDecode(body) as Map<String, dynamic>;
    } finally {
      client.close();
    }
  }
}
