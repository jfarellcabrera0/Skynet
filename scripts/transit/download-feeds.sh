#!/usr/bin/env bash
# Downloads what the local OpenTripPlanner needs into docker/transit/data
# (gitignored): the Catalonia OSM extract plus the GTFS timetables of FGC,
# Renfe Rodalies/Cercanías and AMB, and TMB when TMB_APP_ID / TMB_APP_KEY are
# set (free keys from https://developer.tmb.cat). Re-run weekly to refresh.
#
#   bash scripts/transit/download-feeds.sh
#   docker compose --profile transit run --rm otp-build   # builds the graph (needs ~6 GB RAM)
#   docker compose --profile transit up -d otp            # serves it on 127.0.0.1:8090
set -euo pipefail

DIR="$(cd "$(dirname "$0")/../.." && pwd)/docker/transit/data"
mkdir -p "$DIR"

fetch() {
    echo "==> $2"
    curl -fL --retry 3 -o "$DIR/$2.tmp" "$1"
    mv "$DIR/$2.tmp" "$DIR/$2"
}

fetch "https://download.geofabrik.de/europe/spain/cataluna-latest.osm.pbf" "cataluna.osm.pbf"
fetch "https://www.fgc.cat/google/google_transit.zip" "fgc.gtfs.zip"
fetch "https://ssl.renfe.com/ftransit/Fichero_CER_FOMENTO/fomento_transit.zip" "renfe-cercanias.gtfs.zip"
fetch "https://www.ambmobilitat.cat/OpenData/google_transit.zip" "amb.gtfs.zip"

if [ -n "${TMB_APP_ID:-}" ] && [ -n "${TMB_APP_KEY:-}" ]; then
    fetch "https://api.tmb.cat/v1/static/datasets/gtfs.zip?app_id=${TMB_APP_ID}&app_key=${TMB_APP_KEY}" "tmb.gtfs.zip"
else
    echo "==> skipping TMB (metro and bus): set TMB_APP_ID and TMB_APP_KEY"
fi

echo "Done. Feeds in $DIR"
