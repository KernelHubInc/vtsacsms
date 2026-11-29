import 'package:flutter/material.dart';
import 'package:vtsa_mobile/design_system/components/vtsa_components.dart';
import 'package:vtsa_mobile/features/charging/application/completion_voice.dart';

class CompletionVoiceCard extends StatelessWidget {
  const CompletionVoiceCard({required this.controller, super.key});
  final CompletionVoiceController controller;

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: controller,
    builder: (context, _) => VtsaCard(
      title: 'Charging completion voice',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text(
            'Hear a short announcement when your charging session is complete.',
          ),
          const SizedBox(height: 16),
          DropdownButtonFormField<CompletionVoice>(
            initialValue: controller.voice,
            decoration: const InputDecoration(
              labelText: 'Announcement language',
            ),
            items: CompletionVoice.values
                .map(
                  (value) =>
                      DropdownMenuItem(value: value, child: Text(value.label)),
                )
                .toList(),
            onChanged: controller.busy
                ? null
                : (value) {
                    if (value != null) controller.select(value);
                  },
          ),
          const SizedBox(height: 12),
          Text(controller.voice.message),
          if (controller.voice != CompletionVoice.off) ...[
            const SizedBox(height: 12),
            VtsaButton(
              label: 'Preview voice',
              icon: Icons.volume_up_outlined,
              variant: VtsaButtonVariant.secondary,
              onPressed: controller.busy ? null : controller.preview,
            ),
          ],
          if (controller.message != null)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Text(
                controller.message!,
                semanticsLabel: controller.message,
              ),
            ),
          const SizedBox(height: 12),
          const Text(
            'Allow notifications and sound in your phone settings. Silent mode and Do Not Disturb may silence the announcement.',
          ),
        ],
      ),
    ),
  );
}
