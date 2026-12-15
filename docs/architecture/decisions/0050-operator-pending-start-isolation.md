# 0050: Operator recovery of an unconfirmed start through connector isolation

Date: 2026-12-15
Status: Candidate for staging verification
Owner: Charging

## Context

Lumina's charger reports vendor `an`, model `an_charging`, firmware `V1.3.17`. The owner identifies the brand as AONENG; the exact physical model and its firmware-specific pending-start abort procedure remain unknown. A plugged-in EV can leave the connector Preparing after an accepted remote start without a transaction. OCPP RemoteStopTransaction needs a transaction ID. Neither Preparing nor an accepted command proves that energy stopped or a reservation can be released.

## Decision

Add two confirmed Admin/Operator session actions, scoped by both Charging session view and remote command permission. They do not grant additional permissions. Require an audit reason and explicit confirmation. Generic restart/unlock remain prohibited for pending sessions.

Requests and dispatch recheck that the initiating human account is enabled and the OCPP/remote-charging feature gates remain enabled. After confirmed isolation has cancelled the session, the existing explicitly confirmed idle Unlock action remains available to its own authorized roles, so a locked cable can be released before disconnection. Restart remains blocked by the unresolved recovery fence. Unlock never clears that fence or returns the connector to service.

Recovery first requests fresh connector status. For an expired unconfirmed prepaid start with no transaction, start, meter or unresolved transaction evidence, it revokes the session token and records cancellation intent. After an Accepted status request and a newer Preparing report on the same online connection, it may send one connector-specific ChangeAvailability(Inoperative). Connector zero and user-supplied wire payloads are forbidden. Each operation permits up to three manual status checks with a one-minute interval and two-minute intent lifetime. Dispatch revalidates authority, identity, protocol, positive connector, connection and evidence under the session lock. No network request runs inside the database transaction.

Only an actual Accepted response plus newer, fresh Unavailable on the current online connection can cancel the original unconfirmed session. Billing's existing idempotent zero-cost settlement contract releases its unused hold. There is no synthetic StopTransaction, receipt, charge or direct Billing table write. Duplicate queue/event/monitor deliveries cannot send a second isolation command or settle twice. Scheduled, rejected, missing, stale, offline or ambiguous results retain funds. A late real transaction uses the existing bounded stop workflow.

After a sent non-rejected isolation, new remote starts are fenced even if another Available report arrives. A separate confirmed Return connector to service action requires explicit operator confirmation that the EV is disconnected and no power is flowing. An Accepted isolation with completed cancellation/settlement can return immediately; a Scheduled/ambiguous isolation requires its expiry plus one minute, no transaction or meter evidence, and a still-unconfirmed or settled unused session. It sends a fresh status check and ChangeAvailability(Operative). Only Accepted plus fresh Available records a durable recovery-restored checkpoint and clears the fence. Preparing does not clear it. Returning an uncertain isolation does not itself settle funds; the existing confirmed-idle policy must independently release the unused hold. Isolation does not prove the firmware forgot its earlier start request; returning a plugged-in EV could resume that intent. No automatic compensation, re-enable, remote start or reset is allowed. No-unplug abort support still requires supplier confirmation.

## Firmware limitations and alternatives

OCPP 1.6 ChangeAvailability requires a response and subsequent actual StatusNotification. It can be Scheduled instead of immediately applied; Preparing-to-Unavailable is not guaranteed while plugged in. AONENG's public material confirms OCPP support but does not establish this V1.3.17 behavior. This workflow is a guarded capability attempt, not a promise of no-unplug recovery. If the charger stays Preparing or schedules isolation, obtain the exact model/manual and supplier-supported abort method. Do not infer support from a simulator or bypass the hold. Reset/unlock were rejected as automatic fallbacks because their effect on this firmware is unverified.

References: [OCPP 1.6 specification, section 5.2](https://downloads.regulations.gov/FHWA-2022-0008-0403/attachment_6.pdf), [AONENG support](https://www.aonengtech.com/contact-us).

## Rollout and rollback

No schema or dependency changes. Deploy all readers before enabling `FEATURE_PENDING_START_RECOVERY` (default false), because the additive command enum values must be readable everywhere. Enable only ChangeAvailability in the existing gateway action allowlist, preserving every existing allowed action. Stage automated protocol/outcome, tenant, UI, replay and wallet tests before production. Keep remote charging, live payments and the existing bounded status refresh enabled.

Disable creation before rollback, drain queued controls and retain readers that understand historical recovery commands. Do not roll back to code that ignores the durable connector fence while recovery remains unresolved. Never automatically return a connector to service during rollback.

Regression coverage: CustomerChargingTest pending recovery cases exercise the real command job, OCPP consumer, lifecycle, Billing settlement, Admin/Operator actions, role revocation, tenant boundary, payload mutation, connection replacement, same-second status precision, stale reports and late transactions.
