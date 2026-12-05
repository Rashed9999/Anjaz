#!/bin/sh
# The checksum is uploaded last so a failed archive copy has no completion marker.
set -eu
archive=$1
destination=$2
for part in "$archive" "$archive.sha256"; do
    if [ ! -s "$part" ] || [ ! -r "$part" ]; then
        exit 1
    fi
done
# rclone also accepts local paths; require a named remote for offsite copies.
case "$destination" in
    -*|:*|*/*:*) exit 1 ;;
    *:*) ;;
    *) exit 1 ;;
esac
rclone copy "$archive" "$destination"
rclone copy "$archive.sha256" "$destination"
