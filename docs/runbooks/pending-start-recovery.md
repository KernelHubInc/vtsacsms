# Recover an unconfirmed start from Admin or Operator

Open **Charging network → Session diagnostics**, find the exact session and charger, then choose **Recover unconfirmed start**. Users need both session-view and remote-command authority for that site. This action appears only for a pre-start session without transaction or delivered energy; the server enforces stricter eligibility and expiry checks.

1. Review the reported firmware and connector status. Enter a reason and confirm that this connector can be taken out of service.
2. Submit once. It first checks fresh status, then may request isolation of this connector only. Inspect **Command diagnostics** for the status and availability command outcomes.
3. Wait for actual **Accepted + Unavailable**. Only that combination, with no charging evidence, permits cancellation and release of the unused hold. Accepted alone, Scheduled, Preparing, timeout and offline status do not permit closure. A late transaction uses the existing stop path.
   If a cable needs releasing after confirmed cancellation, an operator with the existing Unlock permission can request the separately confirmed idle Unlock action in station setup. It retains its idle and no-pending-session checks. Restart stays blocked; Unlock does not return the connector to service.
4. Leave the connector out of service after recovery. To return it later, an operator must confirm the EV is disconnected and no power is flowing, then use the separate **Return connector to service** action. Wait for Accepted plus fresh Available. Preparing does not clear the fence. This precaution prevents a still-plugged EV from resuming a firmware-retained start request. The application never sends a remote start during recovery.

If isolation was Scheduled or its delivery was uncertain, the same explicit return can back it out after the command deadline plus one minute and confirmed EV disconnection. No transaction or meter evidence may exist. The wallet hold stays pending until the separate confirmed-idle cancellation policy sees fresh Available. Returning to service never forces a financial settlement.

Do not use generic Restart or Unlock as a pending-start workaround. Do not edit wallet balances, settled timestamps or connector status. The app's hold must reflect verified outcomes. Duplicate submissions return the existing intent; each isolate/restore operation permits at most three manual status checks. A sent isolation is never silently repeated.

AONENG V1.3.17's exact model and pending-abort behavior remain unverified. The charger may schedule isolation until physical unplugging. If it stays Preparing or responds Scheduled, retain the pending result and obtain the exact model/manual and supplier-supported procedure. This workflow cannot guarantee no-unplug recovery on unsupported firmware.

Deployment: all platform and worker readers must understand both additive command enum values before enabling `FEATURE_PENDING_START_RECOVERY`. Add only ChangeAvailability to the existing authenticated gateway action policy; preserve current actions, remote charging and live payments. Verify the staging rollback-only probe before production. No mobile build, schema migration or new credential is required. Keep compatible readers and the recovery fence during rollback; disabling the flag only prevents new recovery intents.
