#!/bin/bash
# Sestaví obraz pro amd64 a arm64. S přepínačem --push ho nahraje na Docker Hub.
# Běžně to dělá GitHub Actions po vytvoření tagu vX.Y.Z (release.yml).
set -euo pipefail
cd "$(dirname "$0")"

IMAGE="${IMAGE:-docentjaryn/bitcoli-app}"
VERSION="$(cat VERSION)"
OUTPUT=()

if [ "${1:-}" = "--push" ]; then
    [ -z "$(git status --porcelain)" ] || { echo "Commit your changes first." >&2; exit 1; }
    OUTPUT=(--push)
fi

echo "Building $IMAGE:$VERSION"
docker buildx build \
    --platform linux/amd64,linux/arm64 \
    --build-arg VERSION="$VERSION" \
    -t "$IMAGE:$VERSION" \
    -t "$IMAGE:latest" \
    "${OUTPUT[@]}" .
