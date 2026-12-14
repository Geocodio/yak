#!/usr/bin/env bash
# Format check, the project rules and the tests of Yak Quick. Runs from any directory, fails on warnings.
set -u
cd "$(dirname "$0")/.."

failed=0
targets=(App Sources)

fail() {
    echo "rule broken: $1"
    failed=1
}

check() {
    local pattern="$1" label="$2" hits
    hits=$(grep -rnF --include='*.swift' "$pattern" "${targets[@]}" 2>/dev/null || true)
    if [ -n "$hits" ]; then
        echo "$hits"
        fail "$label"
    fi
}

swift format lint --strict --recursive App Sources Tests Package.swift || failed=1

check 'print(' 'print('
check 'NSLog(' 'NSLog('
check 'http://' 'http://'

ats_hits=$(grep -rn 'NSAllowsArbitraryLoads' "${targets[@]}" project.yml 2>/dev/null || true)
if [ -n "$ats_hits" ]; then
    echo "$ats_hits"
    fail 'NSAllowsArbitraryLoads'
fi

# Copy has no em dash, in the code, the catalog, the project and the notes.
dash_hits=$(grep -rn $'\xe2\x80\x94' App Sources Tests scripts project.yml Package.swift README.md Config.example.xcconfig 2>/dev/null || true)
if [ -n "$dash_hits" ]; then
    echo "$dash_hits"
    fail 'em dash'
fi

# Every string the app shows is in the catalog, and the catalog reads.
catalog=App/Resources/Localizable.xcstrings
if ! python3 - "$catalog" <<'PY'
import glob, json, re, sys
keys = set(json.load(open(sys.argv[1]))["strings"])
missing = []
for path in glob.glob("App/**/*.swift", recursive=True):
    for number, line in enumerate(open(path), 1):
        for literal in re.findall(r'\b(?:Text|Button|Label|Toggle|MenuBarExtra)\("((?:[^"\\]|\\.)*)"', line):
            if literal not in keys:
                missing.append(f"{path}:{number}: {literal}")
for entry in missing:
    print(entry)
sys.exit(1 if missing else 0)
PY
then
    fail 'a string is not in Localizable.xcstrings'
fi

swift test -Xswiftc -warnings-as-errors || failed=1

exit "$failed"
