import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:shared_preferences/shared_preferences.dart';

enum CompletionVoice {
  english('en', 'English', 'Your charging session is complete.'),
  tagalog('tl', 'Tagalog', 'Tapos na ang iyong pag-charge.'),
  off('off', 'Off', 'Text notification only');

  const CompletionVoice(this.code, this.label, this.message);
  final String code;
  final String label;
  final String message;
}

final class CompletionVoiceController extends ChangeNotifier {
  CompletionVoiceController({
    required this.preferences,
    required this.ownerId,
    required this.sync,
    this.channel = const MethodChannel('com.vtsa.vtsa_mobile/charging_voice'),
    TargetPlatform? platform,
  }) : platform = platform ?? defaultTargetPlatform;

  final SharedPreferences preferences;
  final String Function() ownerId;
  final Future<bool> Function() sync;
  final MethodChannel channel;
  final TargetPlatform platform;
  bool busy = false;
  String? message;
  String? _openSession;
  bool _disposed = false;

  Future<void> initialize() async {
    if (!supported) return;
    channel.setMethodCallHandler((call) async {
      if (call.method == 'opened' && call.arguments is String) {
        await received(call.arguments as String, opened: true);
      }
    });
    try {
      final session = await channel.invokeMethod<String>('initialSession');
      if (session != null) await received(session, opened: true);
    } on Object {
      // iOS uses Firebase's notification-open handler.
    }
  }

  bool get supported =>
      !kIsWeb &&
      (platform == TargetPlatform.android || platform == TargetPlatform.iOS);
  CompletionVoice get voice => CompletionVoice.values.firstWhere(
    (value) => value.code == preferences.getString('charging_completion_voice'),
    orElse: () => CompletionVoice.english,
  );

  Future<void> select(CompletionVoice value) async {
    if (busy) return;
    busy = true;
    message = null;
    notifyListeners();
    try {
      await preferences.setString('charging_completion_voice', value.code);
      if (!await sync()) {
        message =
            'Saved on this phone. Reconnect and try again to update background alerts.';
      }
    } on Object {
      message = 'Could not update background alerts. Reconnect and try again.';
    } finally {
      busy = false;
      if (!_disposed) notifyListeners();
    }
  }

  Future<void> preview() async {
    if (!supported || voice == CompletionVoice.off || busy) return;
    try {
      await channel.invokeMethod<void>('preview', {'voice': voice.code});
    } on Object {
      message =
          'Voice preview is unavailable. Check your phone volume and try again.';
      if (!_disposed) notifyListeners();
    }
  }

  Future<void> received(String sessionId, {required bool opened}) async {
    // Push is a routing hint. The charging screen reads the authorized session.
    if (!RegExp(
          r'^[0-9A-HJKMNP-TV-Z]{26}$',
          caseSensitive: false,
        ).hasMatch(sessionId) ||
        !supported) {
      return;
    }
    if (opened) {
      _openSession = sessionId;
      if (!_disposed) notifyListeners();
      return;
    }
    // iOS presents the remote notification's bundled sound itself.
    final owner = ownerId();
    if (owner == 'guest') return;
    if (platform != TargetPlatform.android) return;
    final key = 'charging_completion_seen.$owner';
    final seen = preferences.getStringList(key) ?? <String>[];
    if (seen.contains(sessionId)) return;
    await preferences.setStringList(
      key,
      [...seen, sessionId].reversed.take(100).toList().reversed.toList(),
    );
    if (owner != ownerId() || _disposed) return;
    try {
      await channel.invokeMethod<void>('notify', {
        'session_id': sessionId,
        'voice': voice.code,
      });
    } on Object {
      // Notification failure must never interrupt settlement or session recovery.
    }
  }

  String? takeOpenRequest() {
    final session = _openSession;
    _openSession = null;
    return session;
  }

  void clear() => _openSession = null;

  @override
  void dispose() {
    _disposed = true;
    channel.setMethodCallHandler(null);
    super.dispose();
  }
}
