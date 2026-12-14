from datetime import timedelta

import pytest

from app import live_capture
from app.config import Settings
from app.security import KycError
from tests.conftest import signed
from tests.test_live_capture import capture

pytest_plugins = ["tests.test_live_capture"]


def test_production_processor_requires_the_separate_testing_flag_at_startup():
    with pytest.raises(ValueError, match="Production guided capture requires explicit testing"):
        Settings(environment="production", guided_capture_enabled=True)


def test_production_configuration_accepts_explicit_testing_opt_in():
    config = Settings(
        environment="production",
        mode="local",
        storage="s3",
        s3_bucket="synthetic-test-bucket",
        callback_url="https://platform.test/api/v1/webhooks/kyc",
        guided_capture_enabled=True,
        guided_capture_production_testing_enabled=True,
    )
    assert config.guided_capture_enabled
    assert config.guided_capture_production_testing_enabled


@pytest.fixture
def guided(live, isolated, monkeypatch):
    isolated.guided_capture_enabled = True
    _, _, _, analyzer = live
    analyzer.feedback = "no_face"
    monkeypatch.setattr(
        analyzer,
        "analyze_guided",
        lambda content, baseline: live_capture.FrameAnalysis(
            analyzer.check, analyzer.ratio, analyzer.feedback
        ),
        raising=False,
    )
    return live


def test_guided_capture_keeps_two_frames_per_pose_and_allows_only_five_completed_poses(guided):
    service, scope, now, analyzer = guided
    prompt = live_capture.start("01J00000000000000000000003", scope, version=2)
    assert prompt.total_steps == 5 and prompt.protocol_version == 2
    for variant in range(10):
        analyzer.ratio = {"center": 0.0, "left": 0.4, "right": -0.4}[prompt.action]
        now[0] += timedelta(seconds=1)
        data = capture(scope, prompt.token, variant)
        prompt = live_capture.frame("01J00000000000000000000003", data, version=2)
        assert live_capture.frame("01J00000000000000000000003", data, version=2) == prompt
        assert prompt.complete == (variant == 9)
    assert prompt.step == 5 and prompt.action == "complete"
    assert [item.kind for item in service.read("01J00000000000000000000003", scope).evidence] == [
        "selfie"
    ]


def test_guided_and_legacy_tokens_cannot_be_consumed_by_the_other_endpoint(guided):
    _, scope, _, _ = guided
    id = "01J00000000000000000000003"
    prompt = live_capture.start(id, scope, version=2)
    with pytest.raises(KycError, match="LIVE_CHALLENGE_CONFLICT"):
        live_capture.frame(id, capture(scope, prompt.token, 1))
    prompt = live_capture.start(id, scope)
    assert prompt.total_steps == 9
    with pytest.raises(KycError, match="LIVE_CHALLENGE_CONFLICT"):
        live_capture.frame(id, capture(scope, prompt.token, 1), version=2)


def test_guided_capture_is_disabled_by_default_and_requires_production_opt_in(
    live, isolated, monkeypatch
):
    _, scope, _, _ = live
    with pytest.raises(KycError, match="GUIDED_CAPTURE_UNAVAILABLE"):
        live_capture.start("01J00000000000000000000003", scope, version=2)
    isolated.guided_capture_enabled = True
    monkeypatch.setattr(isolated, "environment", "production")
    with pytest.raises(KycError, match="GUIDED_CAPTURE_UNAVAILABLE"):
        live_capture.start("01J00000000000000000000003", scope, version=2)


def test_production_live_capture_requires_both_flags(guided, isolated, monkeypatch):
    _, scope, _, _ = guided
    monkeypatch.setattr(isolated, "environment", "production")
    monkeypatch.setattr(isolated, "guided_capture_production_testing_enabled", True, raising=False)
    prompt = live_capture.start("01J00000000000000000000003", scope, version=2)
    assert prompt.total_steps == 5 and prompt.protocol_version == 2
    isolated.guided_capture_enabled = False
    with pytest.raises(KycError, match="GUIDED_CAPTURE_UNAVAILABLE"):
        live_capture.start("01J00000000000000000000003", scope, version=2)


def test_specific_guidance_does_not_advance_unclear_or_wrong_pose_frames(guided):
    _, scope, now, analyzer = guided
    id = "01J00000000000000000000003"
    prompt = live_capture.start(id, scope, version=2)
    analyzer.check = "unavailable"
    for index, feedback in enumerate(
        ["no_face", "multiple_faces", "move_back", "move_closer", "level_phone", "capture_unclear"]
    ):
        analyzer.feedback = feedback
        now[0] += timedelta(seconds=1)
        prompt = live_capture.frame(id, capture(scope, prompt.token, index), version=2)
        assert prompt.step == 0 and prompt.feedback == feedback
        assert not {"score", "threshold", "landmarks", "image"}.intersection(prompt.model_dump())
    analyzer.check, analyzer.ratio = "passed", 0.4
    now[0] += timedelta(seconds=1)
    prompt = live_capture.frame(id, capture(scope, prompt.token, 10), version=2)
    assert prompt.step == 0 and prompt.feedback == "follow_prompt"
    analyzer.check = "failed"
    now[0] += timedelta(seconds=1)
    with pytest.raises(KycError, match="LIVE_CHECK_FAILED"):
        live_capture.frame(id, capture(scope, prompt.token, 11), version=2)


def test_guided_signed_api_preserves_scope_replay_expiry_and_rejects_client_verdicts(
    guided, client
):
    _, scope, now, _ = guided
    id = "01J00000000000000000000003"
    path = f"/api/v2/verifications/{id}/live/start"
    assert client.post(path, json=scope.model_dump()).status_code == 401
    prompt = signed(client, "POST", path, scope.model_dump()).json()
    data = capture(scope, prompt["token"], 0).model_dump()
    assert (
        signed(client, "POST", path.replace("start", "frame"), {**data, "passed": True}).status_code
        == 422
    )
    assert (
        signed(
            client,
            "POST",
            path.replace("start", "frame"),
            {**data, "tenant_id": "01J00000000000000000000009"},
        ).status_code
        == 404
    )
    result = signed(client, "POST", path.replace("start", "frame"), data)
    assert result.status_code == 200 and result.json()["total_steps"] == 5
    now[0] += timedelta(seconds=1)
    with pytest.raises(KycError, match="LIVE_FRAME_REPLAY"):
        live_capture.frame(id, capture(scope, result.json()["token"], 0), version=2)
    now[0] += timedelta(seconds=21)
    with pytest.raises(KycError, match="LIVE_CHALLENGE_EXPIRED"):
        live_capture.frame(id, capture(scope, result.json()["token"], 1), version=2)
