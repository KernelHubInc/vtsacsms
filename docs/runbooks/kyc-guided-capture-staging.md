# Guided KYC staging acceptance

Owner request: easier setup and corrected face capture; staging APK before production.
See [ADR 0043](../architecture/decisions/0043-guided-staging-kyc-capture.md).

Deploy the compatible processor first, then Laravel, then the staging APK. Set
`KYC_GUIDED_CAPTURE_ENABLED=true` in both protected staging environments only.
The processor must report `KYC_ENVIRONMENT=staging`; Laravel permits only
local/testing/staging and requires the attempt's snapshotted review mode to be manual.
The documented legacy VPS3 `APP_ENV=demo` is accepted only when
`DEPLOY_ENVIRONMENT=staging` and `APP_URL=https://staging.evcspowersolutions.com`
also match. A generic demo deployment or any production runtime is rejected.
Keep automatic verification off. Compile the test APK with
`--dart-define=KYC_GUIDED_CAPTURE=true` and the existing staging build definitions.
No schema, threshold, model, permission or retention change is needed.

The new additive mobile routes are authenticated and tenant-scoped:
`POST /api/v1/kyc/verification/{id}/live/v2/start` and `/frame`.
Start accepts no client verdict. Frame accepts only the existing opaque token and
JPEG/PNG upload (same size/rate limits as version one). Laravel signs corresponding
`/api/v2/verifications/{id}/live/start|frame` processor requests using the existing
private HMAC connection. Responses carry `protocol_version: 2`, `total_steps: 5`,
step, action, feedback, expiry and token. These tokens cannot cross protocol versions.
Existing version-one routes retain nine positions and their original response schema.
An unavailable guided flag or non-manual attempt returns a safe 503 response.

Device acceptance (invited consenting adult testers only):

- Confirm three setup steps, prefilled details, explicit consent, document-specific
  requirements and no submission before all evidence and the live check are complete.
- On the phone that failed, try portrait/landscape and a small screen. Keep the full
  face guide visible; confirm left/right instructions match the front camera.
- Check no-face, two-face, too-close/far, tilt and uncertain frames give useful help
  without advancing. Use a well-lit room and repeat on supported Android devices.
- Complete center, random turn, center, random turn, center. Confirm a reference
  selfie is saved once, then the attempt remains subject to manual review.
- Stop, background, deny permission, interrupt the network, expire a prompt and
  retry. No stale response should complete another camera session.
- Need help stops the camera and opens trusted website Support. Never attach
  identity evidence automatically or mark an incomplete live check as passed.
- Before any production proposal, perform supervised printed/screen/video attack
  and identity continuity evaluation. Synthetic tests establish protocol behavior,
  not biometric accuracy or equivalence to the nine-position challenge.

Rollback: disable the guided flag in staging core/processor; new APKs receive an
unavailable message. Retain old endpoints and the existing reference erasure worker.
No production image, setting or branch is changed by this staging release.

The release audit also required compatible updates to Guzzle 7.18.0,
guzzlehttp/promises 2.6.2, guzzlehttp/psr7 2.13.7 and CommonMark 2.10.12.
The locked dependency audit is clean after those updates. Reinstall from the
reviewed lock file when building Laravel; do not copy PHP onto old dependencies.
