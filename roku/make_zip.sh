#!/bin/sh
# Packs the Roku channel into video-library-roku.zip for sideloading.
# manifest must sit at the top of the zip, so zip from inside this folder.
set -e
cd "$(dirname "$0")"
rm -f video-library-roku.zip
zip -r -q video-library-roku.zip manifest source components images -x '*.DS_Store'
echo "Made $(pwd)/video-library-roku.zip"
