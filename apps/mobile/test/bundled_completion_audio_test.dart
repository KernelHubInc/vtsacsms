import 'dart:io';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';

void main() {
  for (final language in ['en', 'tl']) {
    test(
      '$language completion sound is identical, short PCM audio on both platforms',
      () {
        final android = File(
          'android/app/src/main/res/raw/charging_complete_$language.wav',
        ).readAsBytesSync();
        final apple = File(
          'ios/Runner/charging_complete_$language.wav',
        ).readAsBytesSync();
        expect(apple, android);
        expect(String.fromCharCodes(android.sublist(0, 4)), 'RIFF');
        expect(String.fromCharCodes(android.sublist(8, 12)), 'WAVE');
        final bytes = ByteData.sublistView(android);
        int? format;
        int? channels;
        int? rate;
        int? bits;
        int? dataLength;
        var offset = 12;
        while (offset + 8 <= android.length) {
          final chunk = String.fromCharCodes(
            android.sublist(offset, offset + 4),
          );
          final size = bytes.getUint32(offset + 4, Endian.little);
          expect(offset + 8 + size, lessThanOrEqualTo(android.length));
          if (chunk == 'fmt ') {
            format = bytes.getUint16(offset + 8, Endian.little);
            channels = bytes.getUint16(offset + 10, Endian.little);
            rate = bytes.getUint32(offset + 12, Endian.little);
            bits = bytes.getUint16(offset + 22, Endian.little);
          }
          if (chunk == 'data') dataLength = size;
          offset += 8 + size + size % 2;
        }
        expect((format, channels, rate, bits), (1, 1, 24000, 16));
        expect(dataLength, isNotNull);
        expect(dataLength! / 48000, inInclusiveRange(1, 10));
      },
    );
  }

  test('iOS application target embeds completion sounds in its main bundle', () {
    final project = File(
      'ios/Runner.xcodeproj/project.pbxproj',
    ).readAsStringSync();
    final targets = RegExp(
      r'[A-F0-9]{24} /\* Runner \*/ = \{([\s\S]*?)\n\s*\};',
    ).allMatches(project);
    final target = targets.singleWhere(
      (match) => match[1]!.contains('isa = PBXNativeTarget;'),
    );
    final phaseId = RegExp(
      r'([A-F0-9]{24}) /\* Resources \*/',
    ).firstMatch(target[1]!)![1]!;
    final phase = RegExp(
      '$phaseId /\\* Resources \\*/ = \\{([\\s\\S]*?)\\n\\s*\\};',
    ).firstMatch(project)![1]!;
    for (final language in ['en', 'tl']) {
      final buildId = RegExp(
        '([A-F0-9]{24}) /\\* charging_complete_$language.wav in Resources \\*/ =',
      ).firstMatch(project)![1]!;
      expect(
        phase,
        contains(buildId),
        reason: 'The sound must be in Runner.app, not only RunnerTests.',
      );
    }
  });
}
