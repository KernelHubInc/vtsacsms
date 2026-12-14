# ADR 0043: Guided KYC capture, staged acceptance

Status: Staging implementation; production activation requires device and attack evaluation.

Follow-up: [ADR 0044](0044-guided-kyc-production-testing.md) supersedes the staging-only rollout restriction following the owner's explicit request to test in production. Device and attack acceptance remains pending; no accuracy or certification claim is added.

The owner requested a simpler KYC flow and a staging APK before production. Consent, document requirements, optical assurance, face matching, PAD thresholds, tenant isolation and authorized human review remain required. The mobile flow groups consent/details/ID, photos/live capture, and submission into three user-facing steps.

Existing capture endpoints retain the nine-pose protocol in ADR 0019. Opt-in version-two capture endpoints use five poses (center, random turn, center, random turn, center), with two distinct accepted frames per pose. Opaque server tokens, replay detection, timing, scope, expiry and reference erasure remain enforced. Protocol version is stored in encrypted challenge state; endpoints cannot consume another version's tokens. Version two is gated to staging/local/testing and manual-review attempts in Laravel, and requires an explicit processor flag. It cannot make an automatic-approval attempt eligible for a shorter challenge. No existing attempt's review or assurance policy is rewritten.

Version-two live detection uses a bounded image for YuNet and maps detections back to the original image for crop quality and PAD. This addresses oversized camera faces outside the detector's documented training scale. Face matching retains its original detection pass, with a bounded fallback only when no face was found; multiple detected faces still fail closed. Thresholds and pinned models are unchanged. Separate safe hints distinguish absent/multiple faces, distance, framing, phone tilt and inconclusive capture; no model scores, thresholds, face landmarks or additional photos are logged or exposed. Only the existing accepted reference selfie is retained.

A smaller capture layout keeps the full guide visible; processing feedback does not imply successful detection. The app offers assistance without accepting an incomplete liveness check or automatically submitting identity evidence to Support. The existing review policy remains authoritative.

Roll out processor support first, then Laravel's gated endpoints, then the staging app compiled with KYC_GUIDED_CAPTURE=true. Existing apps keep using version one. Keep production flags off and main unchanged. Device acceptance must include Android/iOS orientation and mirroring, different framing/lighting, slow networks, representative consenting users, printed/screen/video attacks and continuity failures. Automated protocol and model-shape tests do not establish biometric accuracy or equivalent assurance to nine poses. Production promotion requires that evaluation and a separate owner decision.

The legacy staging deployment's APP_ENV=demo is accepted only alongside DEPLOY_ENVIRONMENT=staging and the exact approved staging APP_URL. Production and unrelated demo hosts remain excluded.

Rollback disables the guided-capture flag and returns a safe unavailable response to the experimental app; retain version-one support and encrypted reference cleanup. No schema migration or evidence-retention expansion is required.

References: [ADR 0019](0019-optical-kyc-and-live-capture.md), [YuNet model guidance](https://github.com/opencv/opencv_zoo/tree/main/models/face_detection_yunet).
