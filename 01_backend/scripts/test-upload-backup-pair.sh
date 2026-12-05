#!/bin/sh
# Run from any working directory. No provider or network connection is required.
set -eu
upload=$(cd "$(dirname "$0")" && pwd)/upload-backup-pair.sh
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cd "$work"
mkdir bin destination
cat > bin/rclone <<'MOCK'
#!/bin/sh
set -eu
touch rclone-called
[ "$1" = copy ]
[ "$3" = "test-remote:backups" ]
[ "$2" != "${FAIL_PART:-}" ]
cp "$2" destination/
MOCK
chmod +x bin/rclone
export PATH="$work/bin:$PATH"
archive=sample.sql.gz
printf 'synthetic fixture\n' > "$archive"
remote=test-remote:backups
must_fail() {
    if "$@"; then
        echo "Unexpected upload success" >&2
        exit 1
    fi
}
must_fail sh "$upload" "$archive" "$remote"
test ! -e "destination/$archive"
sha256sum "$archive" > "$archive.sha256"
must_fail sh "$upload" "$archive" "$work/destination"
test ! -e rclone-called
must_fail env FAIL_PART="$archive" sh "$upload" "$archive" "$remote"
test ! -e "destination/$archive.sha256"
must_fail env FAIL_PART="$archive.sha256" sh "$upload" "$archive" "$remote"
test ! -e "destination/$archive.sha256"
sh "$upload" "$archive" "$remote"
(cd destination && sha256sum -c "$archive.sha256")
