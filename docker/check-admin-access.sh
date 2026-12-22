#!/bin/sh
# Refuses an ADMIN_HOST that Traefik cannot use while ADMIN_ALLOWED_IPS is set. Traefik would drop the
# routers from compose.dokploy.yaml then and leave /admin and /api open to everybody.
# Runs in the image build (old containers still serve) and again in `init` (deploys without a build).
# Without ADMIN_ALLOWED_IPS (unset, empty or blank) it does nothing.
# docs/production-docker.md, "Restricting the Administration and the Admin API"
LC_ALL=C
export LC_ALL

[ -n "$(printf '%s' "${ADMIN_ALLOWED_IPS:-}" | tr -d '[:space:]')" ] || exit 0

case "${ADMIN_HOST:-}" in
	'') problem='is missing' ;;
	*[!A-Za-z0-9._-]* | [.-]* | *[.-] | *..*) problem="is not a plain host name: '$ADMIN_HOST'" ;;
	*) exit 0 ;;
esac

echo "ERROR: ADMIN_ALLOWED_IPS is set, but ADMIN_HOST $problem." >&2
echo "Set ADMIN_HOST to the host in the Domains tab (e.g. shop.example.com: no https://, port, slash or space)," >&2
echo "or empty ADMIN_ALLOWED_IPS. /admin and /api would stay open to everybody otherwise." >&2
exit 1
