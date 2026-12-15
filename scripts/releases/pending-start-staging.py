"""Prepare the guarded staging rollout from its previously verified helper."""

import argparse
import hashlib
import json
import re
from pathlib import Path


def generate(template: str, source: str, tree: str) -> str:
    if not re.fullmatch("[0-9a-f]{40}", source) or not re.fullmatch(
        "[0-9a-f]{40}", tree
    ):
        raise ValueError("A full source commit and tree are required")
    replacements = {
        "SOURCE = '79c9855185f61289202dc1f25f513c52d130ff06'": f"SOURCE = '{source}'",
        "TREE = '05315c228abb0ee57156ddb0457c4938cd75384a'": f"TREE = '{tree}'",
        "BASE = 'da683b74badd02ff59cc041811081505171bcf84'": "BASE = '79c9855185f61289202dc1f25f513c52d130ff06'",
        "sha256:156058cca9a862aec5fbea708ec5b771368501637e247952c011030f86d8505a": "sha256:58e6f7dca3a95c01575142af26ba189e3c12c175c1b57c19501aebd7baa37b28",
        "sha256:4c9b2365db59792a0f531f78df0c5f76ff5794bb4041550bad98a29e39dd7312": "sha256:1c1560d533313ae19b11695a3cded33fba3130c338e8d4bab74b9a8bc990339c",
        "sha256:6f6a5399d1400a0803215216259e49eb96cbb67db446acd8c285a8e4693e67f7": "sha256:58e6f7dca3a95c01575142af26ba189e3c12c175c1b57c19501aebd7baa37b28",
        "'production': '75c7d0df30f6743d3cc182074fd54e5f0d38fb4d'": "'production': '79c9855185f61289202dc1f25f513c52d130ff06'",
        "vtsa-csms/platform:user-access-": "vtsa-csms/platform:pending-start-",
        "vtsa-csms/web:user-access-": "vtsa-csms/web:pending-start-",
        "assert environment in ['staging', 'production']": "assert environment == 'staging'",
    }
    result = template
    for before, after in replacements.items():
        if before not in result:
            raise ValueError("The verified deployment baseline has changed")
        result = result.replace(before, after)
    start = result.index(
        "        if environment == 'staging':\n            previous = role_snapshot()"
    )
    end = result.index("        verify(environment, commit)", start)
    result = result[:start] + result[end:]
    start = result.index("\ndef role_snapshot():")
    end = result.index("\nmode = sys.argv[1]", start)
    result = result[:start] + result[end:]
    result = result.replace(
        "        elif mode == 'sync-access':\n            sync_access(commit)\n", ""
    )
    anchor = "    save(root / 'verified.json', result)"
    if result.count(anchor) != 1:
        raise ValueError("Unknown verification layout")
    result = result.replace(
        anchor,
        """    result['pending_start'] = json.loads(out(['docker', 'exec', '-i', name, 'php'], input=(ROOT / 'verify-pending-start.php').read_text()))
    assert result['pending_start'] == {'pending_start': 'verified', 'idle_release_once': True, 'late_start_stop_once': True, 'rolled_back': True}
"""
        + anchor,
    )
    compile(result, "pending-start-node-release", "exec")
    return result


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    for argument in ["output", "template", "receipt", "source", "tree"]:
        parser.add_argument("--" + argument, required=True)
    args = parser.parse_args()
    template = Path(args.template).read_bytes()
    if (
        hashlib.sha256(template).hexdigest()
        != "a7cebe738ff240ecffa24a414e77a866509edb4e9aa2d1f4a893129a5df22fe9"
    ):
        raise ValueError("Deployment template checksum differs")
    receipt = Path(args.receipt).read_bytes()
    if (
        hashlib.sha256(receipt).hexdigest()
        != "a8a276c96ab131190ef0ad633c2a557b86a356ad488fe2c17c7b03f878c2daa1"
    ):
        raise ValueError("Receipt verification checksum differs")
    output = Path(args.output)
    output.mkdir(mode=0o700, parents=True, exist_ok=True)
    files = {
        "node-release.py": generate(template.decode(), args.source, args.tree).encode(),
        "verify-receipt.php": receipt,
        "verify-pending-start.php": (
            Path(__file__).resolve().parents[1] / "probes/pending-start.php"
        ).read_bytes(),
    }
    for name, content in files.items():
        path = output / name
        if path.exists() and path.read_bytes() != content:
            raise ValueError("Existing release file differs: " + name)
        path.write_bytes(content)
        path.chmod(0o600)
    print(
        json.dumps(
            {
                "source": args.source,
                "tree": args.tree,
                "hashes": {
                    name: hashlib.sha256(content).hexdigest()
                    for name, content in files.items()
                },
            }
        )
    )


if __name__ == "__main__":
    main()
