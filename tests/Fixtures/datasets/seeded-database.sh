#!/usr/bin/env bash
# Builds SQLite databases from seed files (SQL that creates and fills the tables).
# Set SOURCE_URL to the folder that holds accounts.sql and catalog.sql.
#
# A database is rebuilt only when its seed changed. The database files are private to the
# sandbox user and its group (mode 0660); the seed copies are readable by everyone (0644).
set -eu

: "${SOURCE_URL:?set SOURCE_URL to the folder that holds the seed files}"
: "${YAK_DATA_DIR:?}"

names="accounts catalog"

cd "$YAK_DATA_DIR"

# A run that was cut off leaves half-written files behind.
find . -maxdepth 1 -name '*.partial' -type f -delete

for name in $names; do
  curl --fail --silent --show-error "$SOURCE_URL/$name.sql" --output "$name.sql.partial"
  if [ -f "$name.sql" ] && [ -f "$name.sqlite" ] && cmp -s "$name.sql" "$name.sql.partial"; then
    rm -f "$name.sql.partial"
    continue
  fi
  sqlite3 "$name.sqlite.partial" < "$name.sql.partial"
  chmod 0660 "$name.sqlite.partial"
  chmod 0644 "$name.sql.partial"
  mv "$name.sqlite.partial" "$name.sqlite"
  mv "$name.sql.partial" "$name.sql"
done

# Remove files that are no longer wanted.
for existing in *; do
  [ -e "$existing" ] || continue
  case " $(for name in $names; do printf '%s.sql %s.sqlite ' "$name" "$name"; done) " in
    *" $existing "*) ;;
    *) rm -rf -- "$existing" ;;
  esac
done

echo "seeded: $names"
