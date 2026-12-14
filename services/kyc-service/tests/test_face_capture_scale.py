import threading
from types import SimpleNamespace

import numpy as np
import pytest

from app.live_capture import LiveAnalyzer
from app.self_hosted import OpenCvFaceMatch
from tests.conftest import synthetic_image


class ScaleDetector:
    def __init__(self, multiple=False):
        self.sizes = []
        self.multiple = multiple

    def setInputSize(self, size):
        self.sizes.append(size)

    def detect(self, image):
        face = np.array(
            [[40, 40, 100, 140, 65, 80, 110, 80, 85, 105, 65, 145, 110, 145, 0.99]],
            dtype=np.float32,
        )
        if self.multiple:
            return None, np.concatenate([face, face])
        return None, face if max(image.shape[:2]) <= 320 else None


def matcher(detector):
    recorded = []

    def align(image, face):
        recorded.append((image.shape, face.copy()))
        return np.zeros((112, 112, 3), dtype=np.uint8)

    face = OpenCvFaceMatch.__new__(OpenCvFaceMatch)
    face.detector = detector
    face.recognizer = SimpleNamespace(
        alignCrop=align, feature=lambda image: np.ones((1, 128), dtype=np.float32)
    )
    return face, recorded


def test_large_camera_face_uses_bounded_detection_and_original_pixels_for_alignment():
    detector = ScaleDetector()
    face, recorded = matcher(detector)
    feature = face.feature(synthetic_image((1800, 2400)))
    assert feature is not None
    assert detector.sizes == [(1200, 1600), (240, 320)]
    assert recorded[0][0] == (1600, 1200, 3)
    assert list(recorded[0][1][:4]) == [200, 200, 500, 700]


def test_multiple_portraits_are_not_resolved_by_retrying_a_smaller_image():
    detector = ScaleDetector(multiple=True)
    face, recorded = matcher(detector)
    assert face.feature(synthetic_image((1800, 2400))) is None
    assert detector.sizes == [(1200, 1600)]
    assert recorded == []


@pytest.mark.parametrize(
    ("probability", "continuity", "expected"),
    [
        ([0.99, 0.01], "passed", "passed"),
        ([0.5, 0.5], "passed", "unavailable"),
        ([0.01, 0.99], "passed", "failed"),
        ([0.99, 0.01], "unavailable", "unavailable"),
        ([0.99, 0.01], "failed", "failed"),
    ],
)
def test_guided_analyzer_uses_original_crop_without_loosening_pad_or_continuity(
    isolated, probability, continuity, expected
):
    isolated.liveness_accept_threshold = 0.9
    isolated.liveness_reject_threshold = 0.1
    detector = ScaleDetector()
    face, _ = matcher(detector)
    face.compare = lambda baseline, content: continuity
    analyzer = LiveAnalyzer.__new__(LiveAnalyzer)
    analyzer.lock = threading.Lock()
    analyzer.face = face
    inputs = []
    analyzer.pad = SimpleNamespace(
        setInput=lambda tensor: inputs.append(tensor.copy()),
        forward=lambda: np.array(probability, dtype=np.float32),
    )
    content = synthetic_image((1800, 2400))
    result = analyzer.analyze_guided(content, content)
    assert detector.sizes == [(240, 320)]
    assert inputs[0].shape == (1, 3, 128, 128)
    assert result.check == expected


def test_guided_analyzer_reports_no_face_without_calling_pad():
    detector = ScaleDetector()
    detector.detect = lambda image: (None, None)
    face, _ = matcher(detector)
    analyzer = LiveAnalyzer.__new__(LiveAnalyzer)
    analyzer.lock = threading.Lock()
    analyzer.face = face
    result = analyzer.analyze_guided(synthetic_image((1800, 2400)), None)
    assert result.feedback == "no_face" and result.check == "unavailable"
