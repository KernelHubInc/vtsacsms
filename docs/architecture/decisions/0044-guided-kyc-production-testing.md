# ADR 0044: Guided KYC production testing with mandatory manual review

Date: 2026-12-14. Owner: product owner. Status: Owner-authorized production testing; device and presentation-attack acceptance pending.

The owner requested production deployment of the simpler KYC flow. Asked whether the staging acceptance checklist had passed, the owner instructed: "Proceed, we will test on production." This changes the rollout sequence in [ADR 0043](0043-guided-staging-kyc-capture.md), without recording unperformed tests as passed. The implementation remains optical checking, not government-issuer verification or certified biometric assurance.

Production requires two explicit settings in both Laravel and its private processor: `KYC_GUIDED_CAPTURE_ENABLED=true` and `KYC_GUIDED_CAPTURE_PRODUCTION_TESTING_ENABLED=true`. Both default to false. Enabling only the staging flag still fails closed in production. Laravel additionally requires automatic verification to be disabled and the individual attempt's snapshotted review policy to be manual. A new app cannot use a five-position challenge for an existing automatic-review attempt. Changing global policy never rewrites an attempt.

The protocol retains two distinct accepted frames per position, signed private requests, scoped and expiring tokens, timing/replay checks, face continuity, existing PAD/matching models and thresholds, encrypted evidence and existing retention. No permission, identity field, schema, issuer-authenticity assertion or automatic approval is added. The nine-position endpoints remain compatible with existing apps. New production mobile builds explicitly select the guided protocol only when the API reports it available.

Deploy and verify the processor before enabling the core flag on both production app nodes. Preserve production/staging isolation, separate database/storage credentials, TLS, current payment/remote-charging configuration and durable records. Save rollback configurations; do not create guessed infrastructure, copy staging secrets or change thresholds. Missing production prerequisites are deployment blockers, not permission to expose the processor publicly.

Production device testing is still required: supported Android/iOS devices and orientations, successful genuine capture, different-person continuity, printed photos and screen/video replay, interruption/expiry/retry, manual review and evidence access. Failures must be recorded and the guided feature disabled or corrected before broader rollout. The explicit testing opt-in is not an assurance certification. Automatic verification must remain off until a separate evaluated and approved change.

Rollback removes either guided flag and returns new clients to the existing unavailable/legacy path. It preserves attempts, evidence, reference cleanup, callbacks and manual decisions. Reverting code is not a database rollback.

Regression coverage: production startup and runtime require both flags; Laravel rejects automatic configuration and automatic-review attempts; existing scope/replay/expiry and legacy-protocol tests continue to apply.
