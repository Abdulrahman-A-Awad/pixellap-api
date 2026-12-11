#!/usr/bin/env bash
# =============================================================================
# Website smoke check THROUGH NGINX (run as deploy; deploy-web.sh calls it after every deploy).
#
#   bash deploy/scripts/smoke-web.sh
#
# Requests every page of the sitemap (en + ar) from https://$DOMAIN, resolved to 127.0.0.1 so it
# really goes through the local Nginx (TLS, proxy buffers, headers). Fails (exit 1) when a page is
# not 200 or its response headers are larger than MAX_HEADER_BYTES.
#
# Why the header limit: on 2026-12-11 /en answered 502 ("upstream sent too big header") because a
# `link` response header had grown past Nginx's proxy_buffer_size. 8 KB leaves headroom under the
# 32k buffer and catches a growing header long before visitors see a 502.
#
# Pre-launch basic auth: set SMOKE_AUTH=user:password (e.g. from a deploy-only 600 file) or the
# pages answer 401 and the check fails with a hint.
# =============================================================================
set -Eeuo pipefail

DOMAIN="${DOMAIN:-ppixelmedia.com}"
MAX_HEADER_BYTES="${MAX_HEADER_BYTES:-8192}"
SMOKE_AUTH="${SMOKE_AUTH:-}"

base="https://${DOMAIN}"
curl_opts=(--silent --http1.1 --max-time 20 --resolve "${DOMAIN}:443:127.0.0.1")
if [[ -n "${SMOKE_AUTH}" ]]; then
    curl_opts+=(--user "${SMOKE_AUTH}")
fi

sitemap="$(curl "${curl_opts[@]}" --fail "${base}/sitemap.xml")" || {
    echo "✗ smoke: ${base}/sitemap.xml did not answer 200 through Nginx." >&2
    exit 1
}

mapfile -t paths < <(grep -o '<loc>[^<]*</loc>' <<<"${sitemap}" \
    | sed -e 's#<loc>##' -e 's#</loc>##' -e "s#^https\?://[^/]*##" | sort -u)

if [[ ${#paths[@]} -lt 2 ]]; then
    echo "✗ smoke: the sitemap lists ${#paths[@]} pages — expected every page in en + ar." >&2
    exit 1
fi

failed=0
largest=0
printf '%-48s %6s %8s %8s\n' "page" "status" "headers" "ttfb"
for path in "${paths[@]}"; do
    [[ -n "${path}" ]] || path="/"
    # size_header = bytes of all response headers (status line included), as sent by Nginx.
    out="$(curl "${curl_opts[@]}" -o /dev/null \
        -w '%{http_code} %{size_header} %{time_starttransfer}' "${base}${path}" || echo "000 0 0")"
    read -r code bytes ttfb <<<"${out}"
    mark=""
    if [[ "${code}" != "200" ]]; then
        mark="  ✗ status"
        failed=1
    fi
    if (( bytes > MAX_HEADER_BYTES )); then
        mark="${mark}  ✗ headers > ${MAX_HEADER_BYTES} B"
        failed=1
    fi
    (( bytes > largest )) && largest=${bytes}
    printf '%-48s %6s %8s %8s%s\n' "${path}" "${code}" "${bytes}" "${ttfb}" "${mark}"
    if [[ "${code}" == "401" && -z "${SMOKE_AUTH}" ]]; then
        echo "  (401 = pre-launch basic auth: run with SMOKE_AUTH=preview:<password>)" >&2
    fi
done

if [[ ${failed} -ne 0 ]]; then
    echo "✗ smoke: ${#paths[@]} pages checked — at least one failed (see ✗ above)." >&2
    exit 1
fi
echo "✓ smoke: ${#paths[@]} pages answer 200 through Nginx, largest headers ${largest} B (limit ${MAX_HEADER_BYTES} B)."
