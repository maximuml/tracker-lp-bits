#!/usr/bin/env bash
# Build + push the production php/openresty images to GHCR and export
# their digests to $GITHUB_OUTPUT/$GITHUB_ENV for the cosign sign +
# attestation steps that follow.
set -euo pipefail

NS=$(echo "$IMAGE_NS" | tr '[:upper:]' '[:lower:]')
SHORT=${GITHUB_SHA::7}
OCI_LABELS="--label org.opencontainers.image.source=https://github.com/${GITHUB_REPOSITORY} \
            --label org.opencontainers.image.revision=${GITHUB_SHA}"

docker build -f .docker/php/Dockerfile.prod \
    --build-arg NEXUSPHP_ENV=prod \
    $OCI_LABELS \
    -t "${NS}/php:sha-${SHORT}" -t "${NS}/php:latest" .

docker build -f .docker/openresty/Dockerfile \
    $OCI_LABELS \
    -t "${NS}/openresty:sha-${SHORT}" -t "${NS}/openresty:latest" .

# The PR-level Trivy gate scans the dev Compose image; the production
# artifacts published here must not ship signed without the same check.
# Scan before the first push — a failing scan aborts the release.
TRIVY_IMAGE=aquasec/trivy@sha256:62b1e65e8869bc4b4c6aa4fa2b21595256c7c2f6018a9d9ad61caf87187c1969 # v0.74.0
for ref in "${NS}/php:sha-${SHORT}" "${NS}/openresty:sha-${SHORT}"; do
    docker run --rm -v /var/run/docker.sock:/var/run/docker.sock \
        "$TRIVY_IMAGE" image --scanners vuln --severity CRITICAL,HIGH \
        --ignore-unfixed --exit-code 1 --quiet "$ref"
done

# GHCR blob pushes flake intermittently ("unknown blob", "blob upload
# invalid", resets) — retry a few times; already-uploaded layers skip
# instantly on retry so this stays cheap. Same pattern as dex()/gh_retry.
dpush() {
    local ref=$1 attempt
    for attempt in 1 2 3 4; do
        if docker push "$ref"; then
            return 0
        fi
        echo "::warning::docker push $ref failed (attempt $attempt/4) — retrying"
        sleep $((attempt * 5))
    done
    return 1
}

dpush "${NS}/php:sha-${SHORT}"
dpush "${NS}/php:latest"
dpush "${NS}/openresty:sha-${SHORT}"
dpush "${NS}/openresty:latest"

# RepoDigests on the local image is populated by `docker push`.
PHP_DIGEST=$(docker inspect --format='{{index .RepoDigests 0}}' "${NS}/php:sha-${SHORT}" | cut -d@ -f2)
OPENRESTY_DIGEST=$(docker inspect --format='{{index .RepoDigests 0}}' "${NS}/openresty:sha-${SHORT}" | cut -d@ -f2)
[ -n "$PHP_DIGEST" ] && [ -n "$OPENRESTY_DIGEST" ] || { echo "digest resolution failed"; exit 1; }
echo "php-digest=${PHP_DIGEST}" >> "$GITHUB_OUTPUT"
echo "openresty-digest=${OPENRESTY_DIGEST}" >> "$GITHUB_OUTPUT"
echo "image-ns=${NS}" >> "$GITHUB_OUTPUT"
echo "PHP_IMAGE_REF=${NS}/php@${PHP_DIGEST}" >> "$GITHUB_ENV"
echo "OPENRESTY_IMAGE_REF=${NS}/openresty@${OPENRESTY_DIGEST}" >> "$GITHUB_ENV"
