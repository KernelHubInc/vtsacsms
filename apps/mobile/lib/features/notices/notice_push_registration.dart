import 'dart:async';

import 'package:dio/dio.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:vtsa_mobile/core/network/api_client.dart';

abstract interface class NoticePushRegistration {
  Future<void> register();
  Future<void> unregister();
  void dispose();
}

final class NoopNoticePushRegistration implements NoticePushRegistration {
  const NoopNoticePushRegistration();

  @override
  Future<void> register() async {}

  @override
  Future<void> unregister() async {}

  @override
  void dispose() {}
}

enum NoticePushStatus {
  idle,
  enabling,
  enabled,
  disabling,
  disableFailed,
  blocked,
  failed,
  unsupported,
}

final class FirebaseNoticePushRegistration extends ChangeNotifier
    implements NoticePushRegistration {
  FirebaseNoticePushRegistration({
    required this.client,
    required this.messaging,
    required this.onNotice,
    this.onOpened,
    this.isBrowser = false,
    TargetPlatform? platform,
    this.webOptedIn = false,
    this.saveWebPreference,
    this.vapidKey,
    this.serviceWorkerScriptPath,
    this.completionVoice,
    this.onChargingCompleted,
  }) : platform = platform ?? defaultTargetPlatform;

  final TargetPlatform platform;
  bool get _isApple => !isBrowser && platform == TargetPlatform.iOS;

  final ApiClient client;
  final FirebaseMessaging messaging;
  final Future<void> Function() onNotice;
  final Future<void> Function()? onOpened;
  final bool isBrowser;
  bool webOptedIn;
  final Future<void> Function(bool)? saveWebPreference;
  final String? vapidKey;
  final String? serviceWorkerScriptPath;
  final String Function()? completionVoice;
  final Future<void> Function(String sessionId, bool opened)?
  onChargingCompleted;
  String? _installationId;

  Future<bool> updateCompletionVoice() async {
    if (!_active || _installationId == null) return false;
    return _sendInstallationId(_installationId!);
  }

  Future<void> handleMessage(
    RemoteMessage message, {
    required bool opened,
  }) async {
    if (!_active) return;
    if (message.data['type'] == 'charging_completed') {
      final sessionId = message.data['session_id'];
      if (sessionId is String) {
        await onChargingCompleted?.call(sessionId, opened);
      }
      return;
    }
    await (opened ? (onOpened ?? onNotice) : onNotice)();
  }

  NoticePushStatus status = NoticePushStatus.idle;
  bool _busy = false;
  int _generation = 0;
  bool _disposed = false;
  Completer<void>? _registered;

  void _setStatus(NoticePushStatus value) {
    if (_disposed) return;
    status = value;
    notifyListeners();
  }

  Future<void> enable() => _register(prompt: true);

  Future<void> disable() async {
    if (_busy) return;
    _busy = true;
    _generation++;
    _active = false;
    _setStatus(NoticePushStatus.disabling);
    webOptedIn = false;
    await saveWebPreference?.call(false);
    final removed = await _removeServerRegistration();
    var unsubscribed = false;
    try {
      await messaging.unregister();
      unsubscribed = true;
    } on Object {
      // Either successful removal stops this app's delivery; retry if both fail.
    }
    _setStatus(
      removed || unsubscribed
          ? NoticePushStatus.idle
          : NoticePushStatus.disableFailed,
    );
    _busy = false;
  }

  StreamSubscription<String>? _registrations;
  StreamSubscription<RemoteMessage>? _openedMessages;
  StreamSubscription<RemoteMessage>? _foregroundMessages;
  bool _active = false;

  @override
  Future<void> register() async {
    if (isBrowser && !webOptedIn) return;
    await _register(prompt: !isBrowser);
  }

  Future<void> _register({required bool prompt}) async {
    if (_busy || _disposed || status == NoticePushStatus.unsupported) return;
    _busy = true;
    final generation = ++_generation;
    _setStatus(NoticePushStatus.enabling);
    _registrations ??= messaging.onRegistered.listen((installationId) {
      if (_active) unawaited(_sendInstallationId(installationId));
    }, onError: (Object _) {});
    _openedMessages ??= FirebaseMessaging.onMessageOpenedApp.listen((message) {
      unawaited(handleMessage(message, opened: true));
    });
    _foregroundMessages ??= FirebaseMessaging.onMessage.listen((message) {
      unawaited(handleMessage(message, opened: false));
    });

    try {
      // The browser permission call must happen directly from the button gesture.
      final permission = prompt
          ? await messaging.requestPermission()
          : await messaging.getNotificationSettings();
      if (permission.authorizationStatus != AuthorizationStatus.authorized &&
          permission.authorizationStatus != AuthorizationStatus.provisional) {
        _active = false;
        await _removeServerRegistration();
        try {
          await messaging.unregister();
        } on Object {
          // Keep the permission-denied guidance even when offline cleanup fails.
        }
        _setStatus(
          permission.authorizationStatus == AuthorizationStatus.denied
              ? NoticePushStatus.blocked
              : NoticePushStatus.idle,
        );
        return;
      }
      if (_disposed || generation != _generation) return;
      if (_isApple) {
        await messaging.setForegroundNotificationPresentationOptions(
          alert: true,
          badge: false,
          sound: true,
        );
        // APNs can finish registering after permission has already been granted.
        var ready = false;
        for (var attempt = 0; attempt < 40; attempt++) {
          if (_disposed || generation != _generation) return;
          if (await messaging.getAPNSToken() != null) {
            ready = true;
            break;
          }
          await Future<void>.delayed(const Duration(milliseconds: 250));
        }
        if (!ready) {
          throw StateError('Apple notification registration timed out.');
        }
      }
      if (_disposed || generation != _generation) return;
      _active = true;
      _registered = Completer<void>();
      // Attach the error handler before an asynchronous registration can fail.
      final result = _registered!.future.timeout(const Duration(seconds: 25));
      await Future.wait([
        messaging.register(
          vapidKey: vapidKey,
          serviceWorkerScriptPath: serviceWorkerScriptPath,
        ),
        result,
      ]);
      if (!_active || _disposed) return;
      if (isBrowser) {
        webOptedIn = true;
        await saveWebPreference?.call(true);
      }
      _setStatus(NoticePushStatus.enabled);
      final openingMessage = await messaging.getInitialMessage();
      if (openingMessage != null) {
        await handleMessage(openingMessage, opened: true);
      }
    } on Object {
      _setStatus(NoticePushStatus.failed);
    } finally {
      _busy = false;
    }
  }

  Future<bool> _sendInstallationId(String installationId) async {
    try {
      await client.dio.put<void>(
        '/api/v1/mobile/notification-device',
        data: {
          'platform': isBrowser ? 'web' : (_isApple ? 'ios' : 'android'),
          'installation_id': installationId,
          if (completionVoice != null && !isBrowser)
            'completion_voice': completionVoice!(),
        },
      );
      if (_registered?.isCompleted == false) _registered!.complete();
      _installationId = installationId;
      return true;
    } on DioException {
      if (_registered?.isCompleted == false) {
        _registered!.completeError(StateError('Registration failed'));
      }
      _setStatus(NoticePushStatus.failed);
      return false;
    }
  }

  Future<bool> _removeServerRegistration() async {
    try {
      await client.dio.delete<void>('/api/v1/mobile/notification-device');
      return true;
    } on DioException {
      return false;
    }
  }

  @override
  Future<void> unregister() async {
    _generation++;
    if (!_active) return;
    _active = false;
    if (_registered?.isCompleted == false) _registered!.complete();
    await _removeServerRegistration();
    try {
      await messaging.unregister();
    } on Object {
      // The server registration is also removed when its access token is revoked.
    }
  }

  @override
  void dispose() {
    _disposed = true;
    _generation++;
    _active = false;
    unawaited(_registrations?.cancel());
    unawaited(_openedMessages?.cancel());
    unawaited(_foregroundMessages?.cancel());
    super.dispose();
  }
}
