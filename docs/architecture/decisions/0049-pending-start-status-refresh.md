# 0049: Bounded status refresh for a cancelled, unconfirmed start

Date: 2026-12-15
Status: Accepted for staging verification
Owner: Charging

## Context

Lumina accepted a mobile RemoteStartTransaction but sent no transaction or meter evidence. Preparing and heartbeats do not prove a physical start or an idle connector. The existing confirmed-idle recovery correctly retained the reservation, but relied entirely on unsolicited connector status updates.

## Decision

After customer cancellation, a terminal start command and the existing start-deadline buffer, Charging may enqueue a session-bound `refresh_status` command. The only wire action is TriggerMessage requesting StatusNotification for that session's connector (and EVSE for OCPP 2.0.1). The authenticated gateway's existing command contract is reused. No remote start is retried, and no reset, unlock, configuration change or synthetic stop is introduced.

The monitor serializes requests under the session lock, issues at most three checks per session and waits at least one minute between terminal attempts. Queue authorization and dispatch both revalidate the tenant, original customer attribution, connector/protocol identity, pending cancellation and current online connection. Changed targets, late starts, disconnected/replaced sockets and mutated payloads deny dispatch. A status-command response never changes a physical session or releases money.

The existing confirmed-idle policy remains authoritative: fresh Available on the current connection after both deadlines plus one minute, no transaction/start/meter evidence and no unresolved inbound transaction/meter events. Billing's idempotent zero-cost settlement releases the unused reservation. Late starts while cancellation remains pending continue through the existing bounded remote-stop workflow.

The mobile screen explains unconfirmed start/cancellation and lets drivers return Home or Activity without clearing the persisted attempt. It advises checking the charger and EV and disconnecting only if no power is flowing and the charger permits it. Another start remains blocked while the outcome is unresolved.

## Rollout and limitations

The v1 session command projection documents the additive diagnostic type `refresh_status`; generated clients must recognize it when displaying command history. The mobile charging-session contract and its physical state values remain unchanged.

`FEATURE_PENDING_START_STATUS_REFRESH` defaults false. Deploy every core application/worker reader before enabling it; old code cannot read the new enum value. Enable gateway TriggerMessage while preserving all existing allowed actions. Verify both protocol payloads in contract tests and staging simulation before activation. No schema migration or credential change is needed. Before an application rollback, disable the feature and drain/resolve status checks; retain a compatible reader for historical `refresh_status` rows.

An unsupported/rejected/timed-out check, Preparing, stale/offline status or missing evidence keeps the reservation pending. Three exhausted checks require operator investigation. This does not diagnose charger firmware, EV scheduling or cable/handshake faults; charger-side logs and a supervised device test remain necessary. Do not resolve a financial record by elapsed time alone.

Regression coverage: CustomerChargingTest accepted-without-start, bounded retries, idle settlement once, tenant isolation, payload/connection revalidation and stop-on-late-start; charging_journeys_test pending cancellation navigation; gateway test_protocols connector-specific status payloads for 1.6J and 2.0.1.
