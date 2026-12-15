# Charger Command State Machine

**Status:** Phase 7 implemented baseline  
**Owner:** Charging

Charger commands describe delivery of an intent to the OCPP gateway. They never assert a physical charging fact. Each command is tenant-owned, identified by a ULID, correlated to one session and connector, protected by a tenant-unique idempotency key, and has an explicit UTC expiry.

```mermaid
stateDiagram-v2
    [*] --> REQUESTED
    REQUESTED --> DISPATCHED: gateway request begins
    REQUESTED --> REJECTED: precondition or gateway rejection
    REQUESTED --> EXPIRED: deadline before dispatch
    DISPATCHED --> ACKNOWLEDGED: valid OCPP response accepted
    DISPATCHED --> REJECTED: negative OCPP response
    DISPATCHED --> TIMED_OUT: bounded response deadline
    DISPATCHED --> DELIVERY_UNKNOWN: transport outcome ambiguous
    ACKNOWLEDGED --> [*]
    REJECTED --> [*]
    TIMED_OUT --> [*]
    DELIVERY_UNKNOWN --> [*]
    EXPIRED --> [*]
```

`ACKNOWLEDGED` means only that the protocol peer returned an accepted response. A remote-start command cannot transition a session to `CHARGING`; `StartTransaction` for 1.6J or `TransactionEvent(Started/Updated)` evidence for 2.0.1 is required. A remote-stop timeout does not prove whether the transaction stopped.

The encrypted authorization token payload is decrypted only at the gateway client boundary and is never returned by the API or written to logs/events. Requested commands emit `charging.command.requested.v1`; dispatch emits `charging.command.dispatched.v1`; acknowledged outcomes emit `charging.command.completed.v1`; all negative terminal outcomes emit `charging.command.failed.v1` with the exact terminal state and safe reason.

The scheduled `charging:expire-operations` workflow re-checks persisted state under a tenant context. It expires undispatched commands, times out dispatched commands, and separately expires an acknowledged start whose physical start deadline elapsed.

## Unresolved decisions

Operator-controlled `recover_pending_start` and `restore_recovery_connector` use connector-specific ChangeAvailability with a preceding fresh status check. Acknowledged Scheduled is not isolation evidence; only the actual Accepted response plus a fresh resulting status can complete the operation. The durable fence and explicit return-to-service workflow are defined in [ADR 0050](decisions/0050-operator-pending-start-isolation.md).

Cancelled unconfirmed starts may use a bounded `refresh_status` command to request a connector-specific StatusNotification. Its response never changes session or payment state. See [ADR 0049](decisions/0049-pending-start-status-refresh.md) for tenant/connection guards, retry limits and the deployment gate.

Automatic prepaid stops now use the narrowly authorized service-job contract and bounded recovery described in [ADR 0029](decisions/0029-automatic-prepaid-stop-recovery.md). Each retry is a new intent for the same transaction; expired/terminal intents are never reopened. Acknowledged/ambiguous stops require fresh continuing-flow evidence before another attempt, and stop confirmation remains physical transaction evidence. This does not authorize replay of remote starts or unrelated commands.

- Retry policy for `DELIVERY_UNKNOWN` outside the narrowly bounded automatic prepaid-stop case.
- Production gateway service credential and command transport topology.
- Per-operator command deadlines and maximum outstanding commands per charger.

