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

  test('ends a session saved before pharmacy codes (token without one)', () async {
    var requests = 0;
    var signedOut = 0;
    final client = ApiClient(
      client: MockClient((request) async {
        requests++;
        return http.Response('{"success":true,"data":{}}', 200);
      }),
    )
      ..token = 'abc'
      ..onUnauthorized = () => signedOut++;

    await expectLater(
      client.get('me'),
      throwsA(isA<ApiException>().having((e) => e.isUnauthorized, 'isUnauthorized', isTrue)),
    );
    expect(signedOut, 1);
    expect(requests, 0);
  });

  for (final refusal in [
    (404, 'tenant_not_found', 'Pharmacy not found.'),
    (403, 'tenant_cancelled', 'This pharmacy is no longer on the platform.'),
  ]) {
    test('signs out when the pharmacy is gone (${refusal.$2})', () async {
      var signedOut = 0;
      final client = ApiClient(
        client: MockClient((request) async => http.Response(
              '{"message":"${refusal.$3}","code":"${refusal.$2}"}',
              refusal.$1,
            )),
      )
        ..token = 'abc'
        ..tenant = 'acme'
        ..onUnauthorized = () => signedOut++;

      await expectLater(client.get('me'), throwsA(isA<ApiException>()));
      expect(signedOut, 1);
    });
  }
}
