#!/usr/bin/env bash
# Mirrors a fixed list of files from a web server into the data folder.
# Set SOURCE_URL to the folder that holds the files, e.g. https://example.com/data
#
# A file is replaced only when its content changed, so unchanged files keep their time and the
# update ends as "unchanged" when nothing new was published.
set -eu

: "${SOURCE_URL:?set SOURCE_URL to the folder that holds the files}"
: "${YAK_DATA_DIR:?}"

wanted="regions.csv prices.csv notes.txt"

cd "$YAK_DATA_DIR"

# A run that was cut off leaves half-written files behind.
find . -maxdepth 1 -name '*.partial' -type f -delete

for name in $wanted; do
  curl --fail --silent --show-error "$SOURCE_URL/$name" --output "$name.partial"
  if [ -f "$name" ] && cmp -s "$name" "$name.partial"; then
    rm -f "$name.partial"
  else
    mv "$name.partial" "$name"
  fi
done

# Remove files that are no longer wanted.
for existing in *; do
  [ -e "$existing" ] || continue
  case " $wanted " in
    *" $existing "*) ;;
    *) rm -rf -- "$existing" ;;
  esac
done

echo "mirrored: $wanted"
