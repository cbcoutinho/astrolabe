#!/bin/bash
# Configure Nextcloud for E2E testing
set -euox pipefail

# Disable brute force protection and rate limiting for tests
php /var/www/html/occ config:system:set auth.bruteforce.protection.enabled --value=false --type=boolean
php /var/www/html/occ config:system:set ratelimit.protection.enabled --value=false --type=boolean

# Set overwrite.cli.url for correct URL generation
php /var/www/html/occ config:system:set overwrite.cli.url --value="http://localhost:8080"

# Allow connections to internal Docker hostnames (mcp server container)
php /var/www/html/occ config:system:set allow_local_remote_servers --value=true --type=boolean

# Disable first-run wizard
php /var/www/html/occ config:app:set --value false firstrunwizard wizard_enabled

# TEST-ONLY: the session-check endpoint behind person-confirmation-session.spec.ts
# (PersonSessionCheckController). Never set this outside a throwaway test stack.
php /var/www/html/occ config:system:set astrolabe.person_session_check_endpoint_enabled --value=true --type=boolean

# TEST-ONLY: the pact provider-state endpoint, used here to seed a person
# confirmation for approval-confirmations-consume.spec.ts (C3). Never set this
# outside a throwaway test stack.
php /var/www/html/occ config:system:set astrolabe.pact_state_endpoint_enabled --value=true --type=boolean
