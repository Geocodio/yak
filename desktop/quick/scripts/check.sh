#!/usr/bin/env bash
# Format check, the project rules and the tests of Yak Quick. Runs from any directory, fails on warnings.
set -u
cd "$(dirname "$0")/.."

failed=0
targets=(App Sources)

for folder in App Sources Tests App/Resources/Localizable.xcstrings; do
    [ -e "$folder" ] || { echo "missing: $folder"; exit 1; }
done

fail() {
    echo "rule broken: $1"
    failed=1
}

check() {
    local pattern="$1" label="$2" skipped="${3:-}" hits
    hits=$(grep -rnF --include='*.swift' ${skipped:+--exclude="$skipped"} "$pattern" "${targets[@]}" 2>/dev/null || true)
    if [ -n "$hits" ]; then
        echo "$hits"
        fail "$label"
    fi
}

swift format lint --strict --recursive App Sources Tests Package.swift || failed=1

check 'print(' 'print('
check 'NSLog(' 'NSLog('
# The debug renderer draws the message for an address that starts with http; it never sends it.
check 'http://' 'http://' StateRenderer.swift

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

# Every string the app shows is in the catalog, and the catalog reads. A call may run over several lines. A string
# with an interpolation is looked up by its key with each interpolation written as %@.
catalog=App/Resources/Localizable.xcstrings
if ! python3 - "$catalog" <<'PY'
import glob, json, re, sys
# A number is written %lld in the catalog and a string %@; both stand for an interpolation here.
keys = {re.sub(r'%(?:lld|d|f|@)', '%@', key) for key in json.load(open(sys.argv[1]))["strings"]}
calls = (
    r'\b(?:LocalizedStringResource|String\(localized:|Text|Button|Label|Toggle|Window|Section|MenuBarExtra|Menu|Picker|TextField|NSMenuItem\(title:)'
    r'|\.(?:help|accessibilityLabel|navigationTitle)'
)
pattern = re.compile(r'(?:' + calls + r')\(?\s*"((?:[^"\\]|\\.)*)"', re.S)
missing = []
for path in glob.glob("App/**/*.swift", recursive=True) + glob.glob("Sources/**/*.swift", recursive=True):
    text = open(path).read()
    for match in pattern.finditer(text):
        literal = re.sub(r'\\\((?:[^()]|\([^()]*\))*\)', '%@', match.group(1))
        if literal not in keys:
            line = text.count("\n", 0, match.start()) + 1
            missing.append(f"{path}:{line}: {literal}")
for entry in missing:
    print(entry)
sys.exit(1 if missing else 0)
PY
then
    fail 'a string is not in Localizable.xcstrings'
fi

swift test -Xswiftc -warnings-as-errors || failed=1

exit "$failed"
