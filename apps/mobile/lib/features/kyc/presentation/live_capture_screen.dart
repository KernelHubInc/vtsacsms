import 'dart:async';
import 'dart:typed_data';

import 'package:camera/camera.dart';
import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:vtsa_mobile/core/errors/app_failure.dart';
import 'package:vtsa_mobile/design_system/components/vtsa_components.dart';
import 'package:vtsa_mobile/features/kyc/data/capture_cleanup.dart';
import 'package:vtsa_mobile/features/kyc/domain/kyc_repository.dart';
import 'package:vtsa_mobile/features/kyc/domain/live_challenge.dart';
import 'package:vtsa_mobile/features/kyc/presentation/capture_guide.dart';
import 'package:vtsa_mobile/features/kyc/presentation/capture_viewport.dart';
import 'package:vtsa_mobile/features/kyc/presentation/live_capture_feedback.dart';

class LiveCaptureScreen extends StatefulWidget {
  const LiveCaptureScreen({
    required this.repository,
    required this.verificationId,
    this.supportUrl,
    this.guidedCapture = const bool.fromEnvironment('KYC_GUIDED_CAPTURE'),
    super.key,
  });
  final KycRepository repository;
  final String verificationId;
  final Uri? supportUrl;
  final bool guidedCapture;

  @override
  State<LiveCaptureScreen> createState() => _LiveCaptureScreenState();
}

class _LiveCaptureScreenState extends State<LiveCaptureScreen>
    with WidgetsBindingObserver {
  CameraController? camera;
  LiveChallenge? challenge;
  String? error;
  bool running = false;
  bool opening = false;
  bool checking = false;
  bool serviceDisabled = false;
  int generation = 0;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  Future<void> stop() async {
    generation++;
    running = false;
    opening = false;
    checking = false;
    challenge = null;
    final previous = camera;
    camera = null;
    if (mounted) setState(() {});
    await previous?.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed &&
        (camera != null || opening || running)) {
      unawaited(stop());
      if (mounted) {
        setState(
          () => error = 'Camera session interrupted. Start a new live check.',
        );
      }
    }
  }

  Future<void> openCamera() async {
    if (opening || camera != null) return;
    final session = ++generation;
    bool active() => mounted && generation == session;
    setState(() {
      opening = true;
      error = null;
      challenge = null;
      checking = false;
      serviceDisabled = false;
    });
    CameraController? created;
    try {
      final status = await widget.repository.status();
      if (!active()) return;
      if (status['enabled'] != true) {
        throw const AppFailure(
          kind: FailureKind.server,
          message: 'Identity verification is temporarily unavailable.',
          code: 'KYC_DISABLED',
        );
      }
      if (widget.guidedCapture &&
          status['guided_live_capture_available'] != true) {
        throw const AppFailure(
          kind: FailureKind.server,
          message: 'The guided face check is not available yet.',
          code: 'GUIDED_CAPTURE_UNAVAILABLE',
        );
      }
      final devices = await availableCameras();
      if (!active()) return;
      final front = devices
          .where((device) => device.lensDirection == CameraLensDirection.front)
          .firstOrNull;
      if (front == null) {
        throw CameraException('NoFrontCamera', 'Front camera unavailable');
      }
      created = CameraController(
        front,
        ResolutionPreset.high,
        enableAudio: false,
      );
      camera = created;
      await created.initialize();
      if (!active()) return;
      setState(() => opening = false);
    } on AppFailure catch (failure) {
      if (active()) {
        serviceDisabled = const {
          'KYC_DISABLED',
          'GUIDED_CAPTURE_UNAVAILABLE',
        }.contains(failure.code);
        error = liveFailureMessage(failure);
        await stop();
      }
    } catch (_) {
      if (active()) {
        error =
            'Allow front camera access in your device settings, then reopen the camera.';
        await stop();
      }
    }
  }

  Future<void> start() async {
    final created = camera;
    if (running || created == null || !created.value.isInitialized) return;
    final session = ++generation;
    bool active() => mounted && generation == session;
    setState(() {
      running = true;
      error = null;
      challenge = null;
      checking = true;
    });
    try {
      final initial = LiveChallenge.fromJson(
        await widget.repository.startLive(widget.verificationId),
      );
      if (!active()) return;
      setState(() {
        challenge = initial;
        checking = false;
      });
      while (active() && !challenge!.complete) {
        await Future<void>.delayed(const Duration(milliseconds: 750));
        if (!active()) return;
        if (DateTime.now().isAfter(challenge!.expiresAt)) {
          throw const FormatException('Challenge expired');
        }
        XFile? capture;
        Uint8List? bytes;
        try {
          setState(() => checking = true);
          capture = await created.takePicture();
          bytes = await capture.readAsBytes();
          if (!active()) return;
          if (bytes.length > 2 * 1024 * 1024) {
            throw const FormatException('Frame too large');
          }
          final response = await widget.repository.liveFrame(
            widget.verificationId,
            challenge!.token,
            bytes,
          );
          if (!active()) return;
          setState(() {
            challenge = LiveChallenge.fromJson(response);
            checking = false;
          });
        } finally {
          bytes?.fillRange(0, bytes.length, 0);
          if (capture != null) await deleteTemporaryCapture(capture.path);
        }
      }
      if (active()) {
        await stop();
        if (mounted) Navigator.of(context).pop(true);
      }
    } on CameraException {
      if (active()) {
        setState(
          () => error =
              'Allow front camera access in your device settings, then try again.',
        );
      }
    } on AppFailure catch (failure) {
      if (active()) {
        setState(() {
          serviceDisabled = const {
            'KYC_DISABLED',
            'GUIDED_CAPTURE_UNAVAILABLE',
          }.contains(failure.code);
          error = liveFailureMessage(failure);
        });
      }
    } catch (_) {
      if (active()) {
        setState(
          () => error =
              'The live check could not be completed. Use even lighting and start again.',
        );
      }
    } finally {
      if (active()) await stop();
    }
  }

  Future<void> getHelp() async {
    await stop();
    if (!mounted) return;
    final contact = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Need help with your face check?'),
        content: const Text(
          'The camera is stopped. Try facing a light source, holding the phone at eye level and keeping your whole face visible. If this keeps happening, contact support with your phone model and the error reference. Do not send ID or face photos through a support ticket.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('Try again'),
          ),
          if (widget.supportUrl?.scheme == 'https')
            TextButton(
              onPressed: () => Navigator.pop(context, true),
              child: const Text('Contact support'),
            ),
        ],
      ),
    );
    if (contact == true) {
      final uri = widget.supportUrl;
      if (uri != null) {
        await launchUrl(uri, mode: LaunchMode.externalApplication);
      }
    }
  }

  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);
    unawaited(camera?.dispose());
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    bottomNavigationBar: SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(20, 8, 20, 12),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            VtsaAlertRegion(
              title: 'Live check needs attention',
              message: error,
            ),
            if (serviceDisabled)
              FilledButton(
                onPressed: () => Navigator.of(context).pop(false),
                child: const Text('Return to verification'),
              ),
            if (!running && !serviceDisabled)
              FilledButton(
                onPressed: opening
                    ? null
                    : camera?.value.isInitialized == true
                    ? start
                    : openCamera,
                child: Text(
                  opening
                      ? 'Opening camera…'
                      : camera?.value.isInitialized == true
                      ? 'I’m ready — start live check'
                      : error == null
                      ? 'Open camera'
                      : 'Reopen camera',
                ),
              ),
            if (running)
              TextButton(onPressed: stop, child: const Text('Stop camera')),
            TextButton(onPressed: getHelp, child: const Text('Need help?')),
          ],
        ),
      ),
    ),
    appBar: AppBar(title: const Text('Live identity check')),
    body: SafeArea(
      child: LayoutBuilder(
        builder: (context, constraints) {
          final wide = constraints.maxWidth > constraints.maxHeight * 1.3;
          final prompt = ConstrainedBox(
            constraints: BoxConstraints(
              maxHeight: constraints.maxHeight * (wide ? 1 : .45),
            ),
            child: SingleChildScrollView(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 8, 16, 12),
                child: challenge != null
                    ? LivePrompt(challenge: challenge!, checking: checking)
                    : Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            running
                                ? 'Preparing your live check…'
                                : 'Position your face',
                            style: Theme.of(context).textTheme.titleLarge,
                          ),
                          const SizedBox(height: 8),
                          const Text(
                            'Hold your phone at eye level, with your whole face in the oval. No audio is recorded.',
                          ),
                        ],
                      ),
              ),
            ),
          );
          final viewport = CaptureViewport(
            fillAvailable: true,
            camera: camera,
            opening: opening,
            guide: camera?.value.isInitialized == true
                ? LiveFaceGuide(
                    state: LiveScanState.from(
                      challenge,
                      checking: running && checking,
                    ),
                  )
                : const CaptureGuide(face: true),
          );
          if (wide) {
            return Row(
              children: [
                Expanded(child: prompt),
                Expanded(child: viewport),
              ],
            );
          }
          return Column(
            children: [
              prompt,
              Expanded(child: viewport),
            ],
          );
        },
      ),
    ),
  );
}

class LivePrompt extends StatelessWidget {
  const LivePrompt({required this.challenge, this.checking = false, super.key});
  final LiveChallenge challenge;
  final bool checking;

  @override
  Widget build(BuildContext context) => Semantics(
    liveRegion: true,
    child: Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: Theme.of(context).colorScheme.primaryContainer,
        borderRadius: BorderRadius.circular(16),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              HeadMovementCue(
                action: challenge.action,
                hold: challenge.feedback == 'hold_still' || challenge.complete,
                compact: true,
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Text(
                  challenge.instruction,
                  style: Theme.of(context).textTheme.titleMedium,
                ),
              ),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            'Position ${(challenge.step + 1).clamp(1, challenge.totalSteps)} of ${challenge.totalSteps} · Automatic capture',
            style: Theme.of(context).textTheme.bodySmall,
          ),
          const SizedBox(height: 8),
          if (checking) const LinearProgressIndicator(),
          Text(checking ? 'Checking your position…' : challenge.guidance),
        ],
      ),
    ),
  );
}

String liveFailureMessage(AppFailure failure) {
  final message = switch (failure.code) {
    'KYC_DISABLED' =>
      'Identity verification is temporarily unavailable. Return to the verification page and check again later. Reopening your camera will not resolve this.',
    'GUIDED_CAPTURE_UNAVAILABLE' =>
      'The guided face check is not available in this environment yet. Return to verification and contact support.',
    'LIVE_CHALLENGE_EXPIRED' =>
      'The movement took too long. Restart and follow each prompt as it appears.',
    'LIVE_CHALLENGE_CONFLICT' || 'LIVE_FRAME_REPLAY' =>
      'This camera session is no longer current. Restart the live check.',
    'LIVE_CHECK_FAILED' =>
      'We could not confirm the live check. Use even lighting, keep your face visible and try again.',
    'DOCUMENT_IMAGE_TOO_BLURRY' =>
      'The camera image is blurry. Clean the lens, hold the phone steady and try again.',
    'IMAGE_RESOLUTION_TOO_LOW' =>
      'The camera image is too small. Try a device with a higher-resolution front camera.',
    'FILE_TOO_LARGE' =>
      'The camera image is too large. Restart the live check and try again.',
    'RATE_LIMITED' || 'LIVE_CAPTURE_TOO_FAST' =>
      'Too many attempts. Wait a minute before restarting the live check.',
    _ =>
      failure.kind == FailureKind.offline || failure.kind == FailureKind.timeout
          ? failure.message
          : 'The live check could not finish. Restart it, or try again later if this continues.',
  };
  final code = failure.code;
  final reference = failure.correlationId;
  return [
    message,
    if (code != null && RegExp(r'^[A-Z_]{1,64}$').hasMatch(code)) 'Code: $code',
    if (reference != null &&
        RegExp(r'^[0-9A-HJKMNP-TV-Z]{26}$').hasMatch(reference))
      'Reference: $reference',
  ].join('\n');
}
