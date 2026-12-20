#!/bin/sh
# Usage: .github/scripts/security-scan.sh (needs Docker). Exits 1 on a finding, 2 when the scan could not run.
set -u
cd "$(dirname "$0")/../.." || exit 2

IMAGE=semgrep/semgrep:1.189.0@sha256:2408c330d17e5454690bb878ecbe48161ca20dca131c763128f0dc4b01e27d40

if ! command -v semgrep >/dev/null 2>&1; then
	docker pull --quiet "$IMAGE" >/dev/null || { echo "The Semgrep image could not be pulled."; exit 2; }
	git ls-files -z --cached --others --exclude-standard | COPYFILE_DISABLE=1 tar --null -T - -cf - |
		docker run --rm -i "$IMAGE" sh -c 'mkdir /scan && cd /scan && tar -xf - && exec sh .github/scripts/security-scan.sh'
	exit $?
fi

report=$(mktemp -d)
semgrep scan --metrics=off --disable-version-check --quiet --severity ERROR \
	--config p/php --config p/secrets --config p/github-actions --config .semgrep \
	--json --output "$report/semgrep.json" . || { echo "Semgrep could not run."; exit 2; }

python3 - "$report/semgrep.json" <<'PY'
import json, sys
report = json.load(open(sys.argv[1]))
scanned = report['paths']['scanned']
for error in report['errors']:
    if error.get('level') == 'error':
        print('Semgrep error:', error.get('type'))
if not any(path.endswith('.php') for path in scanned):
    print(f'Semgrep read no PHP files ({len(scanned)} files in all), so this scan proves nothing.')
    sys.exit(2)
for finding in report['results']:
    rule = finding['check_id'].split('.')[-1]
    print(f"{finding['path']}:{finding['start']['line']}  {rule}")
    print('    ' + (finding['extra']['message'] if rule.startswith('cwa-') else finding['extra'].get('metadata', {}).get('source', '')))
print(f"{len(report['results'])} serious findings in {len(scanned)} files.")
sys.exit(1 if report['results'] else 0)
PY
