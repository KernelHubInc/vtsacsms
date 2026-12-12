import 'dart:typed_data';

import 'package:camera_platform_interface/camera_platform_interface.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:vtsa_mobile/core/network/api_client.dart';
import 'package:vtsa_mobile/core/storage/token_store.dart';
import 'package:vtsa_mobile/features/kyc/data/api_kyc_repository.dart';
import 'package:vtsa_mobile/features/kyc/domain/live_challenge.dart';
import 'package:vtsa_mobile/features/kyc/presentation/capture_viewport.dart';
import 'package:vtsa_mobile/features/kyc/presentation/live_capture_screen.dart';

import 'kyc_capture_guidance_test.dart'
    show GuidedCamera, LiveRepository, app, preview;

class GuidedRepository extends LiveRepository {
  bool guidedEnabled = true;
  @override
  Future<Map<String, dynamic>> status() async => {
    ...await super.status(),
    'guided_live_capture_available': guidedEnabled,
  };
  @override
  Future<Map<String, dynamic>> startLive(String id) async => prompt();
}

Map<String, dynamic> prompt({
  int version = 2,
  int steps = 5,
  int step = 0,
  String feedback = 'no_face',
}) => {
  'token': 'a' * 64,
  'protocol_version': version,
  'total_steps': steps,
  'step': step,
  'action': 'center',
  'complete': false,
  'feedback': feedback,
  'expires_at': '2026-12-12T00:00:00Z',
};

void main() {
  test(
    'API uses opt-in versioned paths and preserves legacy requests',
    () async {
      for (final guided in [false, true]) {
        final requests = <RequestOptions>[];
        final dio = Dio();
        final client = ApiClient(
          baseUrl: Uri.parse('https://api.example.test'),
          tokenStore: MemoryTokenStore(),
          dio: dio,
        );
        dio.interceptors.add(
          InterceptorsWrapper(
            onRequest: (request, handler) {
              requests.add(request);
              handler.resolve(
                Response(
                  requestOptions: request,
                  statusCode: 200,
                  data: {'data': prompt()},
                ),
              );
            },
          ),
        );
        final repository = ApiKycRepository(client, guidedCapture: guided);
        await repository.startLive('test');
        await repository.liveFrame(
          'test',
          'a' * 64,
          Uint8List.fromList([1, 2, 3]),
        );
        final path = guided ? 'live/v2' : 'live';
        expect(requests.map((request) => request.path), [
          '/api/v1/kyc/verification/test/$path/start',
          '/api/v1/kyc/verification/test/$path/frame',
        ]);
        expect((requests.last.data as FormData).fields.single.value, 'a' * 64);
      }
    },
  );

  for (final size in [
    const Size(320, 640),
    const Size(390, 844),
    const Size(844, 390),
  ]) {
    testWidgets('guided camera and controls remain visible at $size', (
      tester,
    ) async {
      tester.view.physicalSize = size;
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetDevicePixelRatio);
      final previous = CameraPlatform.instance;
      final camera = GuidedCamera();
      CameraPlatform.instance = camera;
      addTearDown(() => CameraPlatform.instance = previous);
      await tester.pumpWidget(
        app(
          LiveCaptureScreen(
            repository: GuidedRepository(),
            verificationId: 'test',
            guidedCapture: true,
          ),
        ),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.text('Open camera'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('I’m ready — start live check'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 100));
      final cameraRect = tester.getRect(find.byType(CaptureViewport));
      final controls = tester.getRect(find.text('Stop camera'));
      expect(cameraRect.height, greaterThan(80));
      expect(cameraRect.bottom, lessThanOrEqualTo(controls.top));
      expect(find.text('Position 1 of 5 · Automatic capture'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await preview(
        tester,
        'guided-${size.width.toInt()}x${size.height.toInt()}',
      );
      await tester.tap(find.text('Need help?'));
      await tester.pumpAndSettle();
      expect(camera.closed, 1);
      expect(find.text('Need help with your face check?'), findsOneWidget);
      expect(find.byType(CaptureViewport).hitTestable(), findsNothing);
      await tester.pumpWidget(const SizedBox());
    });
  }

  testWidgets('disabled guided capture stops before opening the camera', (
    tester,
  ) async {
    final repository = GuidedRepository()..guidedEnabled = false;
    await tester.pumpWidget(
      app(
        LiveCaptureScreen(
          repository: repository,
          verificationId: 'test',
          guidedCapture: true,
        ),
      ),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.text('Open camera'));
    await tester.pumpAndSettle();
    expect(find.text('Return to verification'), findsOneWidget);
    expect(
      find.textContaining('not available in this environment'),
      findsOneWidget,
    );
    await tester.pumpWidget(const SizedBox());
  });
  test(
    'accepts versioned five positions and legacy nine, rejects mixed protocols',
    () {
      expect(LiveChallenge.fromJson(prompt()).totalSteps, 5);
      expect(
        LiveChallenge.fromJson(
          prompt(version: 1, steps: 9, feedback: 'follow_prompt'),
        ).totalSteps,
        9,
      );
      for (final data in [
        prompt(version: 1),
        prompt(steps: 9),
        prompt(step: 5),
        prompt(version: 3),
      ]) {
        expect(() => LiveChallenge.fromJson(data), throwsFormatException);
      }
    },
  );

  testWidgets(
    'compact prompt uses real progress and specific positioning help',
    (tester) async {
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: LivePrompt(
              challenge: LiveChallenge.fromJson(prompt(feedback: 'move_back')),
            ),
          ),
        ),
      );
      expect(find.text('Position 1 of 5 · Automatic capture'), findsOneWidget);
      expect(
        find.text('Move the phone slightly farther away.'),
        findsOneWidget,
      );
      expect(find.textContaining('adjust lighting'), findsNothing);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox());
    },
  );
}
