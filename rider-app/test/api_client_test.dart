import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:redpharma_rider/api/api_client.dart';

void main() {
  test('sends the pharmacy code and token on every call', () async {
    late http.BaseRequest sent;
    final client = ApiClient(
      client: MockClient((request) async {
        sent = request;
        return http.Response('{"success":true,"data":{}}', 200);
      }),
    )
      ..token = 'abc'
      ..tenant = 'acme';

    await client.get('me');

    expect(sent.headers['X-Tenant'], 'acme');
    expect(sent.headers['Authorization'], 'Bearer abc');
  });

  test('sends no pharmacy code before sign-in', () async {
    late http.BaseRequest sent;
    final client = ApiClient(
      client: MockClient((request) async {
        sent = request;
        return http.Response('{"success":true,"data":{}}', 200);
      }),
    );

    await client.post('login', {'phone': '01700000000'});

    expect(sent.headers.containsKey('X-Tenant'), isFalse);
  });
}
