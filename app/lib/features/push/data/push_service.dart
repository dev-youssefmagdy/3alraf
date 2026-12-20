import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';

import '../../../core/error/api_exception.dart';

/// Source of the device's push token (FCM registration token). The real one
/// is `FcmPushTokenProvider` (`fcm_push.dart`), installed in `main.dart` when
/// Firebase starts; tests and unsupported platforms keep the no-op.
abstract class PushTokenProvider {
  /// The current token, or `null` when push is unavailable / not permitted.
  Future<String?> token();
}

/// Default: push is not configured, nothing is registered.
class NoopPushTokenProvider implements PushTokenProvider {
  const NoopPushTokenProvider();

  @override
  Future<String?> token() async => null;
}

/// `POST /devices`, `DELETE /devices`.
class DeviceRepository {
  const DeviceRepository(this._dio);

  final Dio _dio;

  static String get platform => switch (defaultTargetPlatform) {
    TargetPlatform.iOS => 'ios',
    TargetPlatform.android => 'android',
    _ => 'web',
  };

  Future<void> register({
    required String token,
    required String locale,
    String? appVersion,
  }) async {
    try {
      await _dio.post<Object?>(
        '/devices',
        data: {
          'token': token,
          'platform': platform,
          'locale': locale,
          'app_version': ?appVersion,
        },
      );
    } on DioException catch (e) {
      throw ApiException.from(e);
    }
  }

  Future<void> unregister(String token) async {
    try {
      await _dio.delete<Object?>('/devices', data: {'token': token});
    } on DioException catch (e) {
      throw ApiException.from(e);
    }
  }
}
