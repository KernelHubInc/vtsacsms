import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:vtsa_mobile/app/app_dependencies.dart';
import 'package:vtsa_mobile/core/platform/platform_services.dart';
import 'package:vtsa_mobile/design_system/components/driver_components.dart';
import 'package:vtsa_mobile/design_system/components/vtsa_components.dart';
import 'package:vtsa_mobile/design_system/theme/vtsa_tokens.dart';
import 'package:vtsa_mobile/features/accounts/charging_account_screen.dart';
import 'package:vtsa_mobile/features/auth/application/auth_controller.dart';
import 'package:vtsa_mobile/features/charging/presentation/completion_voice_card.dart';

class AccountScreen extends StatelessWidget {
  const AccountScreen({required this.dependencies, super.key});

  final AppDependencies dependencies;

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: dependencies.auth,
    builder: (context, _) {
      final user = dependencies.auth.user;
      return DriverTabPage(
        subtitle: 'Manage your driver profile',
        title: 'Account',
        body: ListView(
          children: [
            if (dependencies.auth.status == AuthStatus.guest) ...[
              VtsaCard(
                eyebrow: 'GUEST MODE',
                title: 'Keep discovery personal',
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Sign in to keep vehicles and favorites separated for your account.',
                    ),
                    const SizedBox(height: VtsaSpacing.lg),
                    VtsaButton(
                      label: 'Sign in',
                      onPressed: () => context.push('/login'),
                    ),
                  ],
                ),
              ),
            ] else ...[
              ChargingAccountSelector(dependencies: dependencies),
              if (dependencies.completionVoice?.supported == true) ...[
                CompletionVoiceCard(controller: dependencies.completionVoice!),
                const SizedBox(height: VtsaSpacing.md),
              ],
              Container(
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: context.vtsaColors.brandSoft,
                  borderRadius: BorderRadius.circular(14),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        CircleAvatar(
                          radius: 24,
                          backgroundColor: Theme.of(
                            context,
                          ).colorScheme.primary,
                          foregroundColor: Colors.white,
                          child: const Icon(Icons.person_outline),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                user?.name ?? 'Power Solutions driver',
                                style: Theme.of(context).textTheme.titleMedium,
                              ),
                              const SizedBox(height: 4),
                              Text(
                                user?.email ??
                                    'Profile temporarily unavailable',
                                style: Theme.of(context).textTheme.bodySmall,
                              ),
                              const SizedBox(height: 6),
                              Text(
                                user?.emailVerified == true
                                    ? 'Email verified'
                                    : 'Email verification needed',
                                style: Theme.of(context).textTheme.bodySmall
                                    ?.copyWith(
                                      color: user?.emailVerified == true
                                          ? context.vtsaColors.success
                                          : null,
                                    ),
                              ),
                            ],
                          ),
                        ),
                      ],
                    ),
                    if (user?.mobileNumber != null) Text(user!.mobileNumber!),
                    const SizedBox(height: VtsaSpacing.md),
                    Wrap(
                      spacing: VtsaSpacing.sm,
                      children: [
                        VtsaButton(
                          label: 'View profile',
                          variant: VtsaButtonVariant.secondary,
                          onPressed: () => context.push('/profile'),
                        ),
                        if (user?.emailVerified == false)
                          VtsaButton(
                            label: 'Verify email',
                            variant: VtsaButtonVariant.quiet,
                            onPressed: () => context.push('/verify-email'),
                          ),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(height: VtsaSpacing.md),
              _AccountTile(
                icon: Icons.tune,
                title: 'App setup',
                subtitle: 'Optional preferences for your next charge',
                onTap: () => context.push('/onboarding'),
              ),
              if (dependencies.auth.quickUnlock?.device.supported == true)
                _AccountTile(
                  icon: Icons.fingerprint,
                  title: 'PIN & fingerprint',
                  subtitle: 'Set up quick unlock on this phone',
                  onTap: () => context.push('/account/security'),
                ),
              _AccountTile(
                icon: Icons.verified_user_outlined,
                title: 'Identity verification',
                subtitle: 'Check your status or complete verification',
                onTap: () => context.push('/kyc'),
              ),
              _AccountTile(
                icon: Icons.directions_car_outlined,
                title: 'My vehicles',
                subtitle: 'Connector standards and compatibility',
                onTap: () => context.push('/vehicles'),
              ),
              _AccountTile(
                icon: Icons.account_balance_wallet_outlined,
                title: 'Wallet & payments',
                subtitle: 'QR Ph top-ups and charging balance',
                onTap: () => context.go('/wallet'),
              ),
            ],
            const SizedBox(height: VtsaSpacing.md),
            VtsaCard(
              title: 'Privacy choices',
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  _AnalyticsConsent(service: dependencies.analyticsConsent),
                  TextButton(
                    onPressed: () =>
                        _openAccountPage(context, '/privacy-policy'),
                    child: const Text('Privacy policy'),
                  ),
                  TextButton(
                    onPressed: () =>
                        _openAccountPage(context, '/account-deletion'),
                    child: const Text('Request account deletion'),
                  ),
                ],
              ),
            ),
            const SizedBox(height: VtsaSpacing.md),
            if (dependencies.auth.status == AuthStatus.authenticated)
              VtsaButton(
                label: 'Sign out on this device',
                variant: VtsaButtonVariant.secondary,
                loading: dependencies.auth.isBusy,
                onPressed: () async {
                  final confirmed = await showVtsaConfirmationDialog(
                    context: context,
                    title: 'Sign out on this device?',
                    description:
                        'The current access token will be revoked. Local non-sensitive preferences remain on this device.',
                    confirmLabel: 'Sign out',
                  );
                  if (!confirmed) {
                    return;
                  }
                  await dependencies.pushRegistration.unregister();
                  await dependencies.charging.onSignedOut();
                  await dependencies.auth.logout();
                  await Future.wait([
                    dependencies.favorites.load(),
                    dependencies.vehicles.load(),
                  ]);
                  if (context.mounted) {
                    context.go('/welcome');
                  }
                },
              ),
          ],
        ),
      );
    },
  );

  Future<void> _openAccountPage(BuildContext context, String path) async {
    try {
      final opened = await launchUrl(
        dependencies.environment.apiBaseUrl.resolve(path),
        mode: LaunchMode.externalApplication,
      );
      if (opened) return;
    } catch (_) {
      // A browser failure uses the same recovery message as an unavailable browser.
    }
    if (context.mounted) {
      showVtsaAlert(context, message: 'Unable to open this page. Try again.');
    }
  }
}

class ProfileScreen extends StatelessWidget {
  const ProfileScreen({required this.dependencies, super.key});

  final AppDependencies dependencies;

  @override
  Widget build(BuildContext context) {
    final user = dependencies.auth.user;
    return VtsaPageShell(
      eyebrow: 'IDENTITY',
      title: 'Profile',
      body: ListView(
        children: [
          _ReadOnlyField(label: 'Name', value: user?.name ?? 'Unavailable'),
          const SizedBox(height: VtsaSpacing.md),
          VtsaButton(
            label: 'Identity verification',
            onPressed: () => context.push('/kyc'),
            variant: VtsaButtonVariant.secondary,
          ),
          const SizedBox(height: VtsaSpacing.md),
          _ReadOnlyField(label: 'Email', value: user?.email ?? 'Unavailable'),
          const SizedBox(height: VtsaSpacing.md),
          _ReadOnlyField(
            label: 'Email status',
            value: user?.emailVerified == true ? 'Verified' : 'Not verified',
          ),
          if (user?.mobileNumber != null) ...[
            const SizedBox(height: VtsaSpacing.md),
            _ReadOnlyField(label: 'Mobile number', value: user!.mobileNumber!),
          ],
          const SizedBox(height: VtsaSpacing.lg),
          Text(
            'Profile editing will be enabled when the customer profile mutation contract is approved. This release never guesses or stores server-owned identity changes locally.',
            style: Theme.of(context).textTheme.bodySmall?.copyWith(
              color: context.vtsaColors.textMuted,
            ),
          ),
        ],
      ),
    );
  }
}

class FoundationDestinationScreen extends StatelessWidget {
  const FoundationDestinationScreen({
    required this.title,
    required this.description,
    required this.icon,
    super.key,
  });

  final String title;
  final String description;
  final IconData icon;

  @override
  Widget build(BuildContext context) => VtsaPageShell(
    title: title,
    body: VtsaEmptyState(
      icon: icon,
      title: '$title is not part of this release',
      description: description,
    ),
  );
}

class _AnalyticsConsent extends StatefulWidget {
  const _AnalyticsConsent({required this.service});

  final AnalyticsConsentService service;

  @override
  State<_AnalyticsConsent> createState() => _AnalyticsConsentState();
}

class _AnalyticsConsentState extends State<_AnalyticsConsent> {
  bool? _consent;

  @override
  void initState() {
    super.initState();
    widget.service.readConsent().then((value) {
      if (mounted) {
        setState(() => _consent = value ?? false);
      }
    });
  }

  @override
  Widget build(BuildContext context) => SwitchListTile.adaptive(
    contentPadding: EdgeInsets.zero,
    title: const Text('Optional analytics'),
    subtitle: const Text(
      'Allow product-usage analytics. Crash reporting remains separately controlled by release policy.',
    ),
    value: _consent ?? false,
    onChanged: _consent == null
        ? null
        : (value) async {
            setState(() => _consent = value);
            await widget.service.setConsent(value);
          },
  );
}

class _AccountTile extends StatelessWidget {
  const _AccountTile({
    required this.icon,
    required this.title,
    required this.subtitle,
    required this.onTap,
  });

  final IconData icon;
  final String title;
  final String subtitle;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: 8),
    child: VtsaCard(
      padding: EdgeInsets.zero,
      child: ListTile(
        leading: Icon(icon),
        title: Text(title),
        subtitle: Text(subtitle),
        trailing: const Icon(Icons.chevron_right),
        onTap: onTap,
      ),
    ),
  );
}

class _ReadOnlyField extends StatelessWidget {
  const _ReadOnlyField({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) => VtsaCard(
    eyebrow: label,
    child: SelectableText(value, style: Theme.of(context).textTheme.bodyLarge),
  );
}
