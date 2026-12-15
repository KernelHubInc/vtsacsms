"""Derive the isolation rollout from the pinned, previously verified release tools."""

import argparse
import hashlib
from pathlib import Path
import re


def generate(template: str, production: str, source: str, tree: str) -> str:
    assert re.fullmatch('[0-9a-f]{40}', source) and re.fullmatch('[0-9a-f]{40}', tree)
    assert hashlib.sha256(template.encode()).hexdigest() == 'b9ecc8c63794175960ba79cac621ea5d9fa533070612db61a98f6bf9f3dd396b'
    assert hashlib.sha256(production.encode()).hexdigest() == '59e58444d1dcf66e8f01a202edd4c0b63685beb303f3148dba4a03522429ab52'
    replacements = {
        "SOURCE = '5e2231746b54a6e8d2f205e0b90adb3b94452251'": "SOURCE = '" + source + "'",
        "TREE = '7a48716a0a40f859f7bb3a577f890d69bd8671b3'": "TREE = '" + tree + "'",
        "BASE = '79c9855185f61289202dc1f25f513c52d130ff06'": "BASE = '5e2231746b54a6e8d2f205e0b90adb3b94452251'",
        "'production': '79c9855185f61289202dc1f25f513c52d130ff06'": "'production': '5e2231746b54a6e8d2f205e0b90adb3b94452251'",
        'sha256:58e6f7dca3a95c01575142af26ba189e3c12c175c1b57c19501aebd7baa37b28': 'sha256:a7593919ab2b991754deec6a7cdcab0ed73ad244887f2b161c28c4b23ade99f6',
        'sha256:1c1560d533313ae19b11695a3cded33fba3130c338e8d4bab74b9a8bc990339c': 'sha256:dc2dfc59235d8e931d2733cd95a135bc18fb05120c0652d9214b4c5a47d22ac4',
        'platform:pending-start-': 'platform:pending-isolation-',
        'web:pending-start-': 'web:pending-isolation-',
    }
    result = template
    for old, new in replacements.items():
        assert old in result, old
        result = result.replace(old, new)
    start = production.index('def assert_rollout_sessions(name):')
    end = production.index('\ndef prepare(', start)
    gate = production[start:end]
    result = result.replace('\ndef prepare(', '\n' + gate + '\ndef prepare(', 1)
    result = result.replace("    assert current['active'] == 0 and current['remote'] and current['payments'] and current['google'] and current['completion']",
                            "    assert_rollout_sessions('vtsa-csms-' + environment + '-platform-1')\n    assert current['remote'] and current['payments'] and current['google'] and current['completion']", 1)
    result = result.replace("    assert settings('vtsa-csms-' + environment + '-platform-1')['active'] == 0",
                            "    assert_rollout_sessions('vtsa-csms-' + environment + '-platform-1')", 1)
    anchor = 'def source_hashes(commit):\n'
    assert anchor in result
    result = result.replace(anchor, anchor + "    if commit == BASE and (ROOT / 'baseline-hashes.json').exists():\n        return json.loads((ROOT / 'baseline-hashes.json').read_text())\n    if commit == SOURCE and (ROOT / 'image-proof.json').exists():\n        return json.loads((ROOT / 'image-proof.json').read_text())['hashes']\n", 1)
    start = result.index("    result['pending_start'] = json.loads(")
    end = result.index("    save(root / 'verified.json', result)", start)
    result = result[:start] + """    if environment == 'staging':
        result['pending_recovery'] = json.loads(out(['docker', 'exec', '-i', name, 'php'], input=(ROOT / 'verify-isolation.php').read_text()))
        assert result['pending_recovery'] == {'pending_recovery': 'verified', 'isolation_release_once': True, 'scheduled_hold_retained': True, 'scheduled_backout': True, 'explicit_restore': True, 'late_start_stop_once': True, 'rolled_back': True}
""" + result[end:]
    start = result.index('\nmode = sys.argv[1]')
    result = result[:start] + """
mode = sys.argv[1]
with Path('/var/lock/vtsa-csms-cluster-release.lock').open('a') as lock:
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    if mode == 'build':
        build()
    else:
        environment, commit = sys.argv[2:4]
        assert environment in ['staging', 'production'] and commit == SOURCE
        if mode == 'prepare':
            prepare(environment, commit, int(sys.argv[4]))
        elif mode == 'deploy':
            deploy(environment, commit)
        elif mode == 'verify':
            verify(environment, commit)
        else:
            raise ValueError('Unknown release phase')
"""
    compile(result, 'pending-isolation-node-release', 'exec')
    return result


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ['template', 'production-template', 'source', 'tree', 'output']:
        parser.add_argument('--' + name, required=True)
    args = parser.parse_args()
    content = generate(Path(args.template).read_text(), Path(args.production_template).read_text(), args.source, args.tree)
    output = Path(args.output)
    assert not output.exists() or output.read_text() == content
    output.write_text(content)
    output.chmod(0o600)
    print(hashlib.sha256(content.encode()).hexdigest())
