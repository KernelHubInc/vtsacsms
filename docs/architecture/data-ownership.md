# Data Ownership and Bounded Contexts

## Charging completion notifications

Notifications owns installation language preference and `charging_completion_deliveries`. Charging invokes the existing `ChargingSummaryQueue` application contract after successful settlement; Identity supplies eligible subject-bound tokens through `PushRecipientQuery`. No cross-context model writes or network calls inside the settlement transaction are introduced. See [ADR 0042](decisions/0042-charging-completion-voice.md) for privacy, retry, retention and staging activation.

## Vehicle reporting query contract (2026-10-27)

`Reporting/Application/VehicleReportQuery` is a read-only operational projection over Assets driver vehicles/garages, Charging sessions/customer attribution, Locations sites, Organizations charging-account names/types and Identity display names. It explicitly joins tenant identifiers, intersects every required permission at each site, and never writes these source tables. It exports current vehicle metadata and frozen session attribution IDs, not an invented historical vehicle snapshot. Only tenant-wide authorized readers may list unvisited vehicles. No contact information, decrypted plate or KYC data is projected. Assets owns normalization of free-text brand/model, including its resumable tenant-scoped backfill. See the [report catalog](../product/report-catalog.md) for semantics and access rules.

**Status:** Normative architecture baseline  
**Rule:** A durable concept has exactly one context authorized to change it.

The admin/operator `MonitoringDashboardQuery` is a Reporting-owned read composition of authorized Locations/Assets, Charging connection and session facts, posted Billing prepaid credits, session Payments and Maintenance work orders. It never writes these sources. Location lists intersect resource-specific permission scopes through `AccessibleSitesQuery`. `StationRevenueQuery` aggregates finalized Charging amounts less the recorded platform fee and limits scoped readers to their authorized sites and the current operator's session attribution. Wallet funding requires tenant-wide Reporting and Payment permissions. Metric semantics and operational limits are defined in `docs/runbooks/monitoring-dashboard.md`.

Identity owns workforce sidebar preferences by tenant, subject and panel. Preferences record link placement and order and are deleted with the tenant or account. The portal applies them to Filament's currently authorized navigation. New links and links whose destination is no longer available fall back to their default section. Existing layouts retain their order. An application rollback can leave saved preferences in place.

Identity verifies account-deletion requests with a short-lived, browser-bound email code. Organizations resolves the tenant from the account's memberships. Support owns the resulting ticket and its audit trail. Account, charging, and financial data changes remain part of the approved privacy process.

## 1. Ownership Rules

1. The owning context defines the concept's invariants, schema, lifecycle, write API, and emitted facts.
2. Other contexts do not import its Eloquent models, write its tables, or recreate a competing source of truth.
3. Cross-context references use stable ULIDs and, where tenant-scoped, the same `tenant_id`. Database foreign keys across context boundaries are avoided unless an ADR proves lifecycle/deployment coupling is acceptable.
4. A synchronous application/query contract is used when the caller needs an immediate decision. An integration event is used to publish a committed fact.
5. Replicated fields are projections: they carry source ID, source version/event ID, and freshness and are never written back as source facts.
6. Reporting and search projections may combine context data but are read-only.
7. Audit evidence records who/what caused a change; it does not transfer ownership.

## 2. Canonical Types

| Type | Owner/representation |
| --- | --- |
| Tenant ID and public IDs | ULID |
| Identity subject ID | ULID owned by Identity |
| Money | `amount_minor` integer/bigint + `currency` ISO 4217 |
| Energy | integer `*_wh` |
| Power | integer `*_w` |
| Duration | integer `*_seconds` |
| Instant | UTC timezone-aware timestamp; ISO 8601 with offset in contracts |
| Local schedule | local date/time rule + IANA timezone; resolved occurrence in UTC |
| Geospatial point | PostGIS WGS 84 SRID 4326 |

## 3. Ownership Matrix

| Context | Owns and may change | May reference/read through contract | Must not own |
| --- | --- | --- | --- |
| **Identity** | Subjects, authenticators, password/SSO links, MFA, sessions, recovery, machine credentials | Tenant/membership status for sign-in authorization | Organization roles, driver sessions, payment tokens |
| **Tenancy** | Tenant lifecycle, entitlements, tenant policy defaults, locale/default settings | Identity actor for audit, commercial subscription reference if later adopted | Organization hierarchy, users' credentials, tenant business records |
| **Organizations** | Organization hierarchy, memberships, role assignments, teams, delegated scopes | Identity subject, tenant lifecycle/entitlements | Login credentials, locations, business transaction data |
| **Locations** | Site/address, geometry, timezone, access/hours, amenities, publication state | Owning organization, asset/public availability projections | Charger identity/configuration, live connector state, tariffs |
| **Assets** | Tenant/subject-scoped driver garages and vehicle compatibility, charger/EVSE/connector/component identity and hierarchy, capabilities, serial/model, commissioning, location/custody history, lifecycle/operational state | Location, organization, Inventory serial handoff, Maintenance recommendations | Live connections, sessions, work orders, stock balances |
| **Charging** | Connection/status projection, charging authorization, protocol-normalized readings, connector reservations, commands, sessions, anomaly review, immutable CDR evidence | Identity/organization access, Assets capabilities/state, tariff eligibility/version/snapshot, payment authorization outcome | Asset lifecycle, tariff definitions, provider payments, invoices |
| **Tariffs** | Tariff, immutable published versions/components/discounts, applicability, schedules, effective periods, deterministic rating semantics and breakdown | Location/asset/org applicability | Sessions, CDRs, invoices, payments, tax registration facts |
| **Payments** | Provider/customer/token references, payment intent/attempt, authorization/capture/refund/dispute state, webhook receipt evidence, tenant wallet top-up limits, ordered presets and custom-amount policy | Payer identity, billable reference, currency/amount request | Raw PAN/CVV, invoice numbering, payout allocation |
| **Billing** | Rated charge, account balance entries, invoice/receipt/credit note, document numbering after market rules | Session final facts, tariff version/calculation, payment allocation/reference, organization seller/buyer snapshot | Payment execution, tariff definitions, tax registration source until defined |
| **Settlements** | Provider report/import, reconciliation match/exception, fee/payout evidence, beneficiary allocation and statement | Payments/refunds/disputes, Billing records, organization/commercial rule snapshot | Provider payment execution, bank credentials, source invoice/session edits |
| **Procurement** | Supplier, requisition, approval, purchase order/revision, expected receipt/return | Organization, requester/approver identity, item references, warehouse destination | On-hand stock, stock ledger, supplier banking credentials unless separately designed |
| **Inventory** | Item catalog, warehouse/bin, lot, serialized stock custody before commissioning, stock ledger/balance projection, reservation, transfer, count | Purchase order expectation, maintenance work order, asset handoff | Purchase approval/commitment, operational asset lifecycle, work order state |
| **Maintenance** | Fault report, work order, schedule, assignment, checklist, service evidence, labor/part-use reference, service history | Asset/location/current restriction, identity/team, Inventory reservation/issue | Asset lifecycle state, stock balance, charger session state |
| **Notifications** | Template/version, preference, notification request, rendering, channel delivery attempt/status | Recipient address through minimal Identity/Organizations query, source record deep link | Source workflow outcome, support correspondence, provider credentials in content |
| **Support** | Support ticket, ticket message, participant link, queue/assignee, category/priority/status, escalation evidence, correspondence/attachment metadata (`support_tickets`, `support_ticket_messages`) | Masked identity and linked operational/financial records | Refunds, payments, remote command outcome, identity credential changes |
| **Reporting** | Projection/checkpoint, governed metric definition, saved report, schedule, export metadata | Events/query contracts from all approved source contexts | Operational source records or mutation APIs |
| **CMS** | Page/navigation/content revision, localization, publish schedule, public media metadata/reference | Published Location/Asset/Tariff projections | Operational location or availability truth, untrusted executable content |
| **Integrations** | Partner/API client registration, scopes, webhook subscription/delivery, import/export job, mapping/version, integration health | Owning context contracts for approved data/actions | Another context's business facts, plaintext reusable secrets |

## 4. High-risk Boundary Clarifications

### Asset, Charging, and Maintenance state

- Assets owns whether equipment is commissioned, in service, restricted, retired, or decommissioned.
- Charging owns its observed connectivity/availability projection and individual session state. An OCPP status does not silently change asset lifecycle.
- Maintenance owns fault/work state. It requests an Assets restriction or return-to-service decision; Assets emits the resulting fact.

### Tariff, Billing, Payments, and Settlements

- Tariffs owns price definitions and deterministic rating semantics/version evidence.
- Billing owns the financial claim/document derived from a finalized session and frozen calculation.
- Payments owns provider-side collection/refund/dispute state; it does not make an invoice paid by editing Billing tables.
- Billing consumes payment allocation facts and maintains account balance/document status through its own contract.
- Settlements proves expected versus provider-reported money and beneficiary allocations; it never fixes differences by altering source payments or invoices.
- Phase 8 enforces these boundaries with `FinalizedChargeDetailRecordQuery`, `PaymentFactsQuery`, `ChargingPaymentCollector`, and `ProviderFinancialGateway`. Cross-context IDs are retained without foreign keys; the owning context validates and changes its own records through these contracts.

### Procurement, Inventory, Assets, and Maintenance

- Procurement approves an expected purchase/receipt; Inventory posts what physically arrived.
- Inventory owns stock custody until a serialized item is commissioned/handed off; Assets owns operational identity thereafter. Removal back to stock is another explicit custody handoff.
- Maintenance reserves and consumes parts through Inventory contracts; typed notes are not stock movements.

### Identity, Organizations, and Tenancy

- Initial administrator provisioning uses Organizations' `AdministratorBootstrap` and Identity's `WorkforceEnrollmentService`. Organizations owns the one-per-tenant reservation and grants; Identity owns pending users, token verifiers and password activation. Its credential-free projection exposes the existing membership user key and public subject ULID only. Completion queries current tenant status and permissions without writing organization records. See [ADR 0032](decisions/0032-initial-administrator-enrollment.md).

- Identity owns `identity_charger_credentials`; Assets owns station identity/version/lifecycle. `GatewayStationQuery`, `GatewayTenantQuery` and `ChargerCredentials` compose the versioned OCPP authentication query without cross-context writes (ADR 0023). Admin provisioning is an explicit transaction; secrets are excluded from events and asset audit snapshots.

- Identity proves who/what authenticated.
- Identity also owns tenant-scoped KYC lifecycle, consent, review and eligibility through `KycService` / `KycEligibility`. The isolated Python processor owns encrypted evidence and processing/outbox records, never core status tables (ADR 0017). Charging and Payments use the eligibility contract; the future wallet workflow must do the same.
- Organizations determines what a tenant member may do and where, using Identity subject IDs.
- Tenancy determines whether the tenant/capability is active. Neither Organizations nor Tenancy stores passwords/authenticators.

### CMS, Locations, and public discovery

- CMS owns editorial prose and presentation structure.
- Locations/Assets/Tariffs/Charging own operational facts. A public projection composes safe fields; editors cannot overwrite availability or price truth.
- Phase 5 public station discovery is a read-only composition of published Location facts, active/public Asset facts, and a Charging-owned connector-status projection. The projection carries UTC observation time and an explicit stale threshold; absent or stale evidence is never represented as live availability.
- Operator and site-host records remain Organizations-owned typed records; Locations stores only their stable references on a Site.

## 5. Permitted Dependency Directions

```mermaid
flowchart LR
    foundation["Identity · Tenancy · Organizations"]
    estate["Locations · Assets"]
    commerce["Charging · Tariffs"]
    finance["Payments · Billing · Settlements"]
    field["Procurement · Inventory · Maintenance"]
    engagement["Notifications · Support · CMS · Integrations"]
    reporting["Reporting projections"]

    foundation --> estate
    foundation --> commerce
    foundation --> finance
    foundation --> field
    estate --> commerce
    estate --> field
    commerce --> finance
    finance --> engagement
    field --> engagement
    estate --> engagement
    commerce --> engagement
    foundation --> engagement
    foundation --> reporting
    estate --> reporting
    commerce --> reporting
    finance --> reporting
    field --> reporting
    engagement --> reporting
```

This diagram shows common information dependency, not permission to import internal code. Where workflows run both directions, each direction uses a public contract or event and preserves ownership—for example Maintenance requests an asset restriction and Assets publishes the decision.

## 6. Transaction and Reference Policy

- Local invariant changes use one owning-context transaction plus outbox/audit records.
- Cross-context synchronous validation must be narrow, side-effect explicit, timeout-bounded, and must not hold a database transaction across external network calls.
- A captured snapshot (for example seller legal name on an invoice) is Billing-owned historical evidence, not a replacement for the current Organizations record.
- Deleting a source entity does not break historical references. Use lifecycle status, retention rules, tombstone-safe identifiers, and display snapshots.
- Events contain the minimum stable facts consumers need. Consumers fetch details through authorized contracts when appropriate.

## 7. Schema and Repository Enforcement

Future implementation should use context-prefixed tables or PostgreSQL schemas, context-local repositories, and architecture tests that reject:

- imports of another module's internal Domain/Infrastructure/Eloquent namespaces;
- writes or migrations targeting another context's tables;
- generic polymorphic writes that evade ownership;
- reporting/CMS/support code that mutates linked operational records; and
- duplicated ownership of customer balance, charger status, or stock quantity.

## 8. Open Decisions

- PostgreSQL schema-per-context versus naming-prefix convention.
- Which cross-context checks need synchronous contracts versus event-driven coordination.
- Whether selected cross-context foreign keys are valuable inside the monolith without blocking future extraction.
- How legal organization/tax snapshots are sourced once launch markets are known.
- Search/index technology and projection refresh method at expected scale.

## 9. Phase 12 Procurement and Inventory Contracts

Procurement and Inventory remain independently owned even though both execute inside the modular monolith:

- Procurement exposes purchase-order receipt validation through `PurchaseOrderReceiptContract`; Inventory cannot update ordered quantities or approval evidence.
- Inventory reports accepted and rejected receipt quantities to Procurement through the contract after posting physical custody evidence.
- Supplier return dispatch is Inventory-owned movement evidence exposed through `SupplierReturnContract`; credit notes and supplier financial settlement are not inferred.
- Maintenance references a work-order ULID when reserving, issuing, or returning parts, but can change stock only through `StockReservationService` and `WorkOrderPartsService`.
- Procurement accounting export uses `VendorInvoiceAccountingAdapter`. The local fake adapter records no credentials, and production provider selection remains an integration decision.
- Reporting consumes accessible warehouse and stock-ledger query contracts. It does not write inventory or cache an authoritative stock balance.

Cross-context references use tenant-owned ULIDs and are revalidated inside the transaction. No gateway, import, report, Filament action, or queue job may write another context's tables directly.

## 10. Phase 13 Maintenance Contracts

- Charging calls Maintenance's `FaultObservationContract` only after tenant, protocol envelope, and enrolled connector mapping are validated. Maintenance stores normalized safe evidence, never raw OCPP credentials or frames.
- Maintenance calls Assets' `AssetMaintenanceContract` to validate site ownership and request restriction/return-to-service. Assets alone changes `lifecycle_status` and emits the owner fact.
- Maintenance calls Inventory's `StockReservationService` and `WorkOrderPartsService` for every reservation, issue, and unused return. Maintenance records references and quantities only after the Inventory owner succeeds.
- Preventive runtime/session/energy checks are read-only Charging queries. Maintenance stores the generated checkpoint and cannot edit source sessions.
- Maintenance dashboard queries combine owned evidence and read-only Inventory movements. They do not become an authoritative stock, asset, or Charging projection.

ADR 0013 makes these directions durable. Cross-context calls stay narrow and local in the modular monolith; no external network call occurs inside their database transaction.

## KYC review policy

Identity owns tenant-scoped `kyc_settings` and the immutable-per-attempt `kyc_verifications.review_mode` and `assurance_profile` snapshots. The processor owns evidence, encrypted expiring live-challenge state and computed checks; it cannot change administrative review policy or core identity eligibility. Only the reference selfie is retained; other camera frames and face features are transient processing data, not a biometric-template database. See [ADR 0019](decisions/0019-optical-kyc-and-live-capture.md).

### Prepaid balances (ADR-0022)

Payments owns `qr_topups`, provider confirmation and QR Ph protocols. Billing owns `prepaid_accounts`, immutable `prepaid_entries`, reservations and financial postings through `PrepaidWallet`. Simulated funds never post to accounting exports. Identity retains KYC eligibility. No cross-context model writes.


### URL-only registered chargers (ADR 0024)

The operator-authorized URL-only mode supersedes mandatory device credentials in ADR 0023 for deployments using `OCPP_CORE_REGISTRATION_URL`. The gateway's service-protected registration query derives tenant/station bindings from active Assets and Tenancy records on every connection, without requiring or verifying a device password. Admin no longer asks for a password. Existing credentials remain unused in this mode. Unknown/inactive IDs and protocol mismatches fail closed. The ID is not proof of device identity: impersonation is possible; network restrictions are recommended. Service bearer authentication and WSS remain enforced. See [ADR 0024](decisions/0024-url-only-registered-chargers.md).

## Prepaid mobile charging (ADR 0026)

Charging owns customer quotes, session ownership, idempotency guards and their payment projection. It requests wallet reservation and settlement only through Billing's `PrepaidWallet` application contract; Charging does not write wallet or ledger tables. Tariffs owns append-only version applicability endings and immutable price snapshots. Assets supplies public connector and pricing-scope queries; Locations supplies site-scope options. These contracts are tenant-scoped. Payments continues to own verified AUB credits independently of charging settlement.

## Shared customer accounts (ADR 0027)

Organizations owns charging-account metadata and exact organization-scoped roles through `ChargingAccounts`; Identity owns verified recipient invitations through `ChargingAccountInvitations`. Assets extends its existing garages/vehicles and owns driver assignments through `DriverVehicles`. Billing owns shared prepaid balances and per-session caps. Payments freezes the top-up destination; Charging freezes driver/account/vehicle/payer attribution and asks Billing to settle that original wallet. Personal subject ownership is retained without moving balances or historical rows. Account selection does not change tenant, operator or OCPP identity. See [ADR 0027](decisions/0027-shared-charging-accounts.md) and the [role/release runbook](../runbooks/shared-charging-accounts.md).

### Network deletion preflight

`Reporting\Application\NetworkReferencesQuery` is a read-only cross-context deletion preflight for tenant-owned network identifiers. It checks current schema columns for location, equipment, generic asset, delegated scope, and target references, including references without foreign keys. Audit records are retained and do not themselves prevent deleting an unused draft. Assets and Locations remain the only writers through `DeleteDraftAsset` and `DeleteUnusedLocation`; no dependent context records are cascaded or rewritten. This preflight runs only on an authorized deletion, never in a list-render loop. Operational and financial records remain protected.

### Station setup and publication (October 2026)

`ProvisionChargingEquipment` owns audited, authorized EVSE/connector creation in
Assets; `ConfigureSiteAccess` owns operating schedules and site publication in
Locations. `StationSetupQuery` is an authorized, read-only Reporting composition
of the asset/location hierarchy, existing Charging presence queries and Tariffs
selection. It never writes observations or financial records. Filament actions
use these owning-context workflows; configuration does not synthesize device
connectivity, availability or a completed session.

### Administrative activity reports

Foundation's `AuditLogQuery` is the tenant-authorized read contract for the immutable
audit ledger. Reporting's `AuditReportQuery` uses it for private queued Excel/PDF
exports, requiring tenant-wide AuditView, AuditExport, ReportingView and ReportingExport. It
does not join or mutate source business records, rewrite history, or export raw
audit payloads. Identity owns authentication/registration evidence, Assets owns
vehicle evidence, Billing owns wallet evidence and Charging owns state-transition
evidence. See [activity log instructions](../runbooks/activity-log.md) for coverage,
privacy, retention limits and rollout.

## Public consumer enrollment (2026-10-30)

Organizations exposes `ConsumerEnrollment` to the Identity registration workflow. It resolves only the configured active consumer fleet organization and fixed `consumer-driver` role in the requested signup tenant, then writes membership and role assignment inside the registration transaction. Tenancy exposes `RegistrationTenantQuery::isActive`. The HTTP controller no longer writes Organizations tables directly. Demo fallback is limited to its existing non-production environment guard; production uses explicit registration configuration and never enables demo mode. Assets still owns initial vehicle creation through `DriverVehicles`. See [mobile registration operations](../runbooks/mobile-registration-and-discovery.md).

## Charging commercial settings

Charging owns `charging_budget_settings` and the final fee projections on sessions. Tariffs owns append-only `platform_fee_policies` and rates the policy frozen in the session tariff snapshot. Billing allocates an explicit platform fee before sharing charging revenue; Notifications and Reporting consume the itemized final amounts. See [ADR 0028](decisions/0028-charging-budgets-and-platform-fees.md) and the [operator runbook](../runbooks/charging-budgets-and-fees.md).


### Charging receipt summary

Charging sends the settled CDR's idle fee, frozen grace seconds and rated billable idle seconds through `ChargingSummaryQueue` for new charging receipts. Notifications owns their immutable delivery summary and presents the same breakdown in HTML, plain text and PDF; it does not re-query mutable tariffs or re-rate financial records. Existing summaries without idle evidence remain identifiable as legacy records. See the [receipt delivery runbook](../runbooks/charging-receipt-delivery.md).

### Support intake and correspondence contracts

Level 3 escalation also invokes Notifications' `SupportEscalationEmails` contract inside the Support transaction. Notifications exclusively owns `support_escalation_deliveries`; Organizations supplies eligible Superadmin public IDs through `SupportSuperAdministrators`, Identity supplies the current verified address, and Support supplies only the ticket reference/priority through `SupportEmailQuery::escalation`. No module writes another owner's records. See [ADR 0041](decisions/0041-level-three-support-email-alerts.md) for rolling compatibility, recipient reauthorization, privacy and failure behavior.

Support owns optional sanitized, encrypted ticket images and the three-level routing field. Image acceptance is atomic with the ticket; authorized staff image reads reuse ticket tenant/site policies. Level labels do not grant access or transfer customer content to Kernel Hub. See [ADR 0037](decisions/0037-private-ticket-images-and-support-levels.md) for bounded file sizes, database storage, private viewing and image retention. Notifications continues to receive text-only email facts through the existing contract.

SUP-001–SUP-004 use Charging's `SupportSessionQuery` and Assets' `SupportStationQuery` for minimal authorized/public target facts. Support owns ticket/message content, idempotency intent and encrypted verified visitor contact. Identity's verified-contact query supplies the current enabled account email without exposing a full identity record.

Support calls Notifications' `SupportEmailRequests` public application contract inside the acceptance transaction. Notifications owns `support_email_deliveries`, including source ULIDs, intent deduplication, claims, attempts and provider acceptance. Support's `SupportEmailQuery` supplies a currently verified recipient and a public message when sending; it never returns an internal note. No network call occurs inside the source or claim transaction. No source descriptions, email addresses or provider error text are copied into delivery telemetry. See ADR 0035 for cache lifetime, visitor contact expiry, scope enforcement and the SMTP crash window.
