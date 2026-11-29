import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:vtsa_mobile/features/charging/application/completion_voice.dart';
import 'package:vtsa_mobile/features/charging/presentation/completion_voice_card.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  const session = '01M00000000000000000000001';
  const channel = MethodChannel('voice-test');
  late SharedPreferences preferences;
  late List<MethodCall> calls;
  var owner = 'driver-one';

  setUp(() async {
    SharedPreferences.setMockInitialValues({});
    preferences = await SharedPreferences.getInstance();
    calls = [];
    owner = 'driver-one';
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(channel, (call) async {
          calls.add(call);
          return null;
        });
  });

  CompletionVoiceController create({
    bool synced = true,
    TargetPlatform platform = TargetPlatform.android,
  }) => CompletionVoiceController(
    preferences: preferences,
    ownerId: () => owner,
    sync: () async => synced,
    channel: channel,
    platform: platform,
  );

  test(
    'English default, Tagalog and Off persist and preview uses selected audio',
    () async {
      final controller = create();
      expect(controller.voice, CompletionVoice.english);
      await controller.preview();
      expect(calls.single.arguments, {'voice': 'en'});
      await controller.select(CompletionVoice.tagalog);
      await controller.preview();
      expect(calls.last.arguments, {'voice': 'tl'});
      expect(create().voice, CompletionVoice.tagalog);
      await controller.select(CompletionVoice.off);
      await controller.preview();
      expect(calls.length, 2);
      expect(create().voice, CompletionVoice.off);
    },
  );

  test(
    'duplicate foreground events and app recreation announce once per owner',
    () async {
      final controller = create();
      await controller.received(session, opened: false);
      await controller.received(session, opened: false);
      await create().received(session, opened: false);
      expect(calls.where((call) => call.method == 'notify'), hasLength(1));
      owner = 'driver-two';
      await create().received(session, opened: false);
      expect(calls.where((call) => call.method == 'notify'), hasLength(2));
    },
  );

  test(
    'tapping routes once without replay; guests and invalid IDs cannot announce',
    () async {
      final controller = create();
      await controller.received('../other-session', opened: true);
      expect(controller.takeOpenRequest(), isNull);
      await controller.received(session, opened: true);
      expect(controller.takeOpenRequest(), session);
      expect(controller.takeOpenRequest(), isNull);
      expect(calls, isEmpty);
      owner = 'guest';
      await controller.received(session, opened: false);
      expect(calls, isEmpty);
    },
  );

  test(
    'iOS relies on notification sound and never plays a second foreground voice',
    () async {
      await create(
        platform: TargetPlatform.iOS,
      ).received(session, opened: false);
      expect(calls, isEmpty);
    },
  );

  test(
    'server lowercase ULIDs and concurrent duplicate events are supported',
    () async {
      final controller = create();
      const lower = '01m8kkwemv86zpxsegxn3djk84';
      await Future.wait([
        controller.received(lower, opened: false),
        controller.received(lower, opened: false),
      ]);
      expect(calls.where((call) => call.method == 'notify'), hasLength(1));
    },
  );

  test(
    'offline setting update reports pending server sync and keeps Off locally',
    () async {
      final controller = create(synced: false);
      await controller.select(CompletionVoice.off);
      expect(controller.voice, CompletionVoice.off);
      expect(controller.message, contains('Reconnect'));
      await controller.received(session, opened: false);
      expect(calls.single.arguments, {'session_id': session, 'voice': 'off'});
    },
  );

  testWidgets(
    'settings show languages, voice preview and notification guidance',
    (tester) async {
      final controller = create();
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(
              child: CompletionVoiceCard(controller: controller),
            ),
          ),
        ),
      );
      expect(find.text('Charging completion voice'), findsOneWidget);
      expect(find.text('Preview voice'), findsOneWidget);
      await tester.tap(find.text('Preview voice'));
      await tester.pump();
      expect(calls.single.method, 'preview');
      await controller.select(CompletionVoice.off);
      await tester.pump();
      expect(find.text('Preview voice'), findsNothing);
      expect(find.textContaining('Do Not Disturb'), findsOneWidget);
    },
  );
}
