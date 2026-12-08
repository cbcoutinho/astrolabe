#!/bin/bash
# Register Keycloak as the user_oidc provider (external-IdP lane, GH #324).
#
# No-op unless the external-IdP overlay is active.
set -euox pipefail

if [ "${EXTERNAL_IDP:-0}" != "1" ]; then
    echo "EXTERNAL_IDP not set, skipping Keycloak provider setup"
    exit 0
fi

REALM_URL="${KEYCLOAK_REALM_URL:?KEYCLOAK_REALM_URL must be set}"
DISCOVERY_URL="$REALM_URL/.well-known/openid-configuration"

echo "Waiting for Keycloak realm at $DISCOVERY_URL ..."
for _ in $(seq 1 60); do
    if curl -sf "$DISCOVERY_URL" >/dev/null 2>&1; then
        break
    fi
    sleep 5
done
curl -sf "$DISCOVERY_URL" >/dev/null

# --unique-uid=0 + --mapping-uid=preferred_username makes the Nextcloud UID the
# Keycloak *username* (`alice`). That deliberately differs from the Keycloak
# `sub` (the user's fixed UUID in keycloak/realm-export.json), which is how
# real deployments look. The lane checks this in
# tests/e2e-external-idp/search.spec.ts.
#
# nextcloud-mcp-server >= 0.249.0 does not take `sub` as the Nextcloud UID: it
# asks Nextcloud who the bearer token belongs to (GET /ocs/v2.php/cloud/user
# with the token) and keys search, app passwords and refresh tokens on that
# answer. Nextcloud can only answer that for a Keycloak token when user_oidc
# validates bearer tokens (--check-bearer=1) and maps them to an account
# (--bearer-provisioning=1), so both stay on.
#
# user_oidc also rejects a self-encoded (JWT) bearer token unless its `aud`
# contains this provider's client id (`nextcloud`). The token Astrolabe hands
# the MCP server is exchanged for the MCP server's audience
# (`nextcloud-mcp-server`), so with the default audience check Nextcloud
# answers 401 to the server's /cloud/user lookup. The server then falls back
# to the token's `sub` and searches an empty collection. That went unnoticed
# while the UID was the `sub`. The lane turns the audience check off;
# user_oidc still checks the token's signature (realm JWKS), issuer and
# expiry.
php /var/www/html/occ config:system:set user_oidc selfencoded_bearer_validation_audience_check \
    --value=false --type=boolean
#
# WARNING: this mapping is safe here only because the lane always starts from
# a fresh stack. Do not change --mapping-uid / --unique-uid on a running
# install: it changes the UID existing users log in as, so they land in new,
# empty accounts and lose access to their files and settings.
php /var/www/html/occ user_oidc:provider keycloak \
    --clientid="${KEYCLOAK_CLIENT_ID:?}" \
    --clientsecret="${KEYCLOAK_CLIENT_SECRET:?}" \
    --discoveryuri="$DISCOVERY_URL" \
    --scope="openid profile email" \
    --unique-uid=0 \
    --mapping-uid="preferred_username" \
    --mapping-display-name="name" \
    --mapping-email="email" \
    --check-bearer=1 \
    --bearer-provisioning=1

php /var/www/html/occ user_oidc:provider keycloak

echo "Keycloak provider registered"
