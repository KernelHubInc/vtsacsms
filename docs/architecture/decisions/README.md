# Architecture Decision Records

ADRs preserve durable architectural choices and their tradeoffs. Accepted ADRs are not rewritten to hide history; a change adds a new ADR and marks the old record superseded.

| ADR | Decision | Status |
| --- | --- | --- |
| [0001](0001-use-a-laravel-modular-monolith.md) | Use a Laravel modular monolith for the core platform | Accepted |
| [0002](0002-separate-ocpp-gateway.md) | Deploy the OCPP gateway separately from the core platform | Accepted |
| [0003](0003-use-postgresql-and-postgis.md) | Use PostgreSQL and PostGIS as the system of record | Accepted |
| [0004](0004-use-redis-for-ephemeral-platform-services.md) | Use Redis for cache, queues, and ephemeral coordination | Accepted |
| [0005](0005-use-flutter-for-the-consumer-mobile-app.md) | Use Flutter for the consumer mobile app | Accepted |
| [0006](0006-abstract-payment-providers.md) | Isolate payment providers behind a capability-aware abstraction | Accepted |
| [0007](0007-enforce-tenant-context-before-rls.md) | Enforce tenant context in the application before RLS rollout | Accepted |
| [0008](0008-use-scoped-rbac-and-revocable-opaque-tokens.md) | Use scoped RBAC and revocable opaque tokens | Accepted |
| [0009](0009-use-sanctum-for-first-party-mobile-authentication.md) | Use Sanctum for first-party mobile authentication | Accepted |
| [0010](0010-use-generated-geography-and-global-charger-identities.md) | Use generated geography points and global charger/QR identities | Accepted |
| [0011](0011-google-maps-adapter.md) | Keep Google Maps behind a public-map adapter with an accessible list fallback | Superseded by 0014 |
| [0012](0012-use-an-immutable-stock-movement-ledger.md) | Use an immutable stock movement ledger | Accepted |
| [0013](0013-use-append-only-maintenance-evidence-and-owner-contracts.md) | Use append-only maintenance evidence and owner-context contracts | Accepted |
| [0014](0014-use-configurable-map-provider-adapters.md) | Use configurable OpenStreetMap and Google adapters across web and Flutter | Accepted |
| [0015](0015-promote-isolated-staging-and-production-stacks.md) | Promote isolated staging and production stacks across two app nodes | Accepted |
| [0016](0016-use-wireguard-for-app-to-data-transport.md) | Use WireGuard for application-to-data transport | Accepted |
| [0017](0017-isolate-kyc-evidence-processing.md) | Isolate private KYC evidence processing; Identity owns status | Accepted for development |
| [0018](0018-private-kyc-deployment-and-review-policy.md) | Private KYC deployments and explicit review policy | Assurance choice superseded by 0019 |
| [0019](0019-optical-kyc-and-live-capture.md) | Optical KYC and a self-hosted live camera challenge | Accepted; production acceptance gated |
| [0020](0020-mobile-pin-and-biometric-unlock.md) | Device-local mobile PIN and biometric unlock | Accepted; physical-device release verification required |
| [0021](0021-driver-onboarding-and-server-garages.md) | Adult onboarding and server-owned driver garages | Accepted for staging |
| [0022](0022-prepaid-balances-and-aub-qrph.md) | Prepaid balances and AUB QR Ph collections | Accepted for simulation; live acceptance gated |
| [0023](0023-authenticate-ocpp-against-platform-stations.md) | Authenticate OCPP against current platform stations and Identity credentials | Superseded for URL-only deployments by 0024 |
| [0024](0024-url-only-registered-chargers.md) | URL-only connections for registered chargers | Accepted by explicit operator request |
| [0025](0025-native-staging-ocpp-runtime.md) | Native systemd gateway with Docker rollback on staging | Accepted by explicit operator request |

| [0026](0026-prepaid-mobile-charging-and-metered-time.md) | Prepaid mobile charging and metered energy-flow time | Staging; physical EV acceptance pending |

| [0028](0028-charging-budgets-and-platform-fees.md) | Customer charging budgets and disclosed platform fees | Accepted; fee activation pending accounting |

| [0029](0029-automatic-prepaid-stop-recovery.md) | Automatic prepaid stop delivery and recovery | Implemented candidate; staging acceptance before production |

| [0030](0030-google-driver-sign-in.md) | Google identity for driver sign-in | Android staging acceptance pending |

| [0031](0031-device-local-welcome-name-hint.md) | Device-local first-name hint on secure welcome | Accepted by explicit product-owner request |

| [0032](0032-initial-administrator-enrollment.md) | Audited initial administrator bootstrap and private enrollment | Accepted by explicit tenant-owner approval |
| [0033](0033-manual-administrator-enrollment.md) | Temporary passwords for pending administrator enrollment | Accepted |

| [0036](0036-ios-driver-notice-push.md) | iOS driver notice delivery through Firebase/APNs | Accepted; signed-device acceptance required |
| [0037](0037-private-ticket-images-and-support-levels.md) | Private multi-image support reports and three routing levels | Accepted |

| [0039](0039-suspended-tail-billing-evidence.md) | Settle confirmed stops after suspended metering | Accepted for staging validation |

| [0040](0040-google-sign-in-across-driver-clients.md) | Google sign-in across driver clients | Candidate; live provider and signed-device acceptance required |

| [0041](0041-level-three-support-email-alerts.md) | Durable Level 3 Superadmin email alerts | Accepted by product-owner request |

| [0043](0043-guided-staging-kyc-capture.md) | Three-step onboarding and versioned guided live capture | Staging candidate; device acceptance required |

| [0044](0044-guided-kyc-production-testing.md) | Explicit production testing of guided KYC with mandatory manual review | Owner-authorized production testing; physical acceptance pending |

## ADR Template

| [0050](0050-operator-pending-start-isolation.md) | Guarded operator isolation and explicit connector return | Candidate for staging verification |


New records should include status, date, owners, context, decision, decision details, consequences, alternatives, risks/controls, and follow-up decisions. Use the next zero-padded number and a stable descriptive filename.
