final class LiveChallenge {
  LiveChallenge.fromJson(Map<String, dynamic> data)
    : token = data['token'] as String,
      action = data['action'] as String,
      step = data['step'] as int,
      totalSteps = data['total_steps'] as int,
      protocolVersion = data['protocol_version'] as int? ?? 1,
      complete = data['complete'] as bool,
      feedback = data['feedback'] as String,
      expiresAt = DateTime.parse(data['expires_at'] as String) {
    if (!RegExp(r'^[a-f0-9]{64}$').hasMatch(token) ||
        !const {'center', 'left', 'right', 'complete'}.contains(action) ||
        !const {
          'follow_prompt',
          'hold_still',
          'face_not_clear',
          'complete',
          'no_face',
          'multiple_faces',
          'move_back',
          'move_closer',
          'level_phone',
          'capture_unclear',
        }.contains(feedback) ||
        step < 0 ||
        step > totalSteps ||
        !((protocolVersion == 1 && totalSteps == 9) ||
            (protocolVersion == 2 && totalSteps == 5)) ||
        (protocolVersion == 1 &&
            !const {
              'follow_prompt',
              'hold_still',
              'face_not_clear',
              'complete',
            }.contains(feedback)) ||
        complete != (action == 'complete') ||
        complete != (step == totalSteps)) {
      throw const FormatException('Invalid camera challenge');
    }
  }

  final String token;
  final String action;
  final int step;
  final int totalSteps;
  final int protocolVersion;
  final bool complete;
  final String feedback;
  final DateTime expiresAt;

  String get guidance => switch (feedback) {
    'no_face' => 'Keep your whole face inside the oval.',
    'multiple_faces' => 'Only you should be in the camera view.',
    'move_back' => 'Move the phone slightly farther away.',
    'move_closer' => 'Move the phone a little closer.',
    'level_phone' => 'Keep the phone upright at eye level.',
    'capture_unclear' ||
    'face_not_clear' => 'Keep still, clean the lens and use even lighting.',
    'hold_still' => 'Position confirmed. Hold still for another moment.',
    'complete' => 'Your live face check is complete.',
    _ => 'Follow the direction shown above, then hold still.',
  };

  String get instruction => switch (action) {
    'left' => 'Slowly turn your head to your left',
    'right' => 'Slowly turn your head to your right',
    'complete' => 'Live check complete',
    _ => 'Look straight at the camera',
  };
}
