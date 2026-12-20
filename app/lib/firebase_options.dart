import 'package:firebase_core/firebase_core.dart';
import 'package:flutter/foundation.dart';

/// Firebase project `alraf-1ccbf` (push notifications). These identifiers are
/// public client configuration, the same values `google-services.json` /
/// `GoogleService-Info.plist` would carry; initialising from Dart means
/// neither file nor the google-services Gradle plugin is needed.
abstract final class DefaultFirebaseOptions {
  static FirebaseOptions get currentPlatform =>
      defaultTargetPlatform == TargetPlatform.iOS ? _ios : _android;

  static const _android = FirebaseOptions(
    apiKey: 'AIzaSyB7Ke6RKcEiAmSiJzcyUfoukTt4Gno_dRY',
    appId: '1:208843737916:android:966ffabb8329716b902c39',
    messagingSenderId: '208843737916',
    projectId: 'alraf-1ccbf',
    storageBucket: 'alraf-1ccbf.firebasestorage.app',
  );

  static const _ios = FirebaseOptions(
    apiKey: 'AIzaSyD0c3p6wa8de8lszon4hNHONAq6vCZVVoU',
    appId: '1:208843737916:ios:d45bf2ebdaa6a2a7902c39',
    messagingSenderId: '208843737916',
    projectId: 'alraf-1ccbf',
    storageBucket: 'alraf-1ccbf.firebasestorage.app',
    iosBundleId: 'com.alraf.shop',
    iosClientId:
        '208843737916-816mqn09m6k8sj7ndpakpuu5egk66vtm.apps.googleusercontent.com',
  );
}
