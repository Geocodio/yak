#!/usr/bin/env bash
# Syncs one dataset version from an S3-compatible store into $YAK_DATA_DIR.
# Every setting arrives as an environment variable, never as an argument.
set -euo pipefail

fail() {
    printf '%s\n' "$1" >&2
    exit 1
}

command -v aws >/dev/null 2>&1 || fail 'The AWS command line tool (aws) is not installed in the base sandbox template.'

for name in YAK_DATA_DIR YAK_DATA_S3_BUCKET YAK_DATA_S3_ENDPOINT YAK_DATA_S3_REGION YAK_DATA_S3_PREFIX YAK_DATA_S3_VERSION_KEY; do
    [ -n "${!name:-}" ] || fail "The setting ${name} is missing."
done

if [ "${YAK_DATA_S3_PATH_STYLE:-0}" = 1 ]; then
    AWS_CONFIG_FILE=$(mktemp)
    export AWS_CONFIG_FILE
    trap 'rm -f "$AWS_CONFIG_FILE"' EXIT
    printf '[default]\ns3 =\n    addressing_style = path\n' > "$AWS_CONFIG_FILE"
fi

store=(--endpoint-url "$YAK_DATA_S3_ENDPOINT" --region "$YAK_DATA_S3_REGION")

if ! raw=$(aws s3 cp "s3://${YAK_DATA_S3_BUCKET}/${YAK_DATA_S3_VERSION_KEY}" - "${store[@]}"); then
    fail "The version key ${YAK_DATA_S3_VERSION_KEY} could not be read from the store."
fi

version=${raw%%$'\n'*}
version=${version//[[:space:]]/}

[[ $version =~ ^[A-Za-z0-9._-]{1,64}$ ]] || fail "The version in ${YAK_DATA_S3_VERSION_KEY} must be 1 to 64 letters, digits, dots, underscores or dashes."

aws s3 sync "s3://${YAK_DATA_S3_BUCKET}/${YAK_DATA_S3_PREFIX}/${version}/" "${YAK_DATA_DIR}/" --delete --only-show-errors "${store[@]}"
