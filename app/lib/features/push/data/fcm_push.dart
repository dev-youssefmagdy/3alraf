import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/routing/app_router.dart';
import '../../../core/routing/link_router.dart';
import '../../../firebase_options.dart';
import '../../startup/application/startup_controller.dart';
import '../application/push_registrar.dart';
import 'push_service.dart';

/// Starts Firebase. `false` (push stays off) on unsupported platforms or
/// when initialisation fails: push must never stop the app from opening.
Future<bool> initFirebase() async {
  if (kIsWeb ||
      (defaultTargetPlatform != TargetPlatform.android &&
          defaultTargetPlatform != TargetPlatform.iOS)) {
    return false;
  }
  try {
    await Firebase.initializeApp(
      options: DefaultFirebaseOptions.currentPlatform,
    );
    return true;
  } on Object {
    return false;
  }
}

/// FCM registration token; asks for the notification permission first.
class FcmPushTokenProvider implements PushTokenProvider {
  const FcmPushTokenProvider();

  @override
  Future<String?> token() async {
    final m = FirebaseMessaging.instance;
    final s = await m.requestPermission();
    if (s.authorizationStatus == AuthorizationStatus.denied) return null;
    // iOS has no FCM token until Apple has issued the APNs one.
    if (defaultTargetPlatform == TargetPlatform.iOS &&
        await m.getAPNSToken() == null) {
      return null;
    }
    // shortcut: token API (deprecated in favour of FID registration, which
    // needs an opt-in flag and a backend that sends to FIDs); migrate both
    // sides together when the token API is removed.
    // ignore: deprecated_member_use
    return m.getToken();
  }
}

/// App-wide push behaviour: guests are registered too (offers go to
/// everyone), refreshed tokens are re-sent, a tapped notification opens its
/// `url` in the app.
// shortcut: no banner while the app is open on Android (the system shows
// notifications only in background), add flutter_local_notifications if needed.
void wireFcm(ProviderContainer c) {
  final m = FirebaseMessaging.instance;
  final registrar = c.read(pushRegistrarProvider);
  // ignore: deprecated_member_use
  m.onTokenRefresh.listen((_) => registrar.register());
  c.listen(startupControllerProvider.select((s) => s.isReady), (_, ready) {
    if (ready) registrar.register();
  });
  m.setForegroundNotificationPresentationOptions(
    alert: true,
    badge: true,
    sound: true,
  );

  String? target(RemoteMessage msg) {
    final uri = Uri.tryParse('${msg.data['url'] ?? ''}');
    if (uri == null || uri.path.isEmpty) return null;
    return rewriteIncomingLocation(uri) ?? uri.path;
  }

  FirebaseMessaging.onMessageOpenedApp.listen((msg) {
    final to = target(msg);
    if (to != null && to != '/') c.read(routerProvider).push(to);
  });
  // Cold start from a notification: the splash opens it after Home.
  m.getInitialMessage().then((msg) {
    if (msg != null) c.read(pendingLinkProvider).uri = target(msg);
  });
}
