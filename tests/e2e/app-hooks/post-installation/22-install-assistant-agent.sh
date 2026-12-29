#!/bin/bash
# Nextcloud 35 lane only: set up the Assistant's agent chat with file
# attachments (assistant-attachments.spec.ts).
#
# - installs the Assistant app from the app store (it needs Nextcloud 35);
# - enables tests/e2e/fake-multimodal-chat, a test-only app with deterministic
#   chat-with-tools providers (text and multimodal), so no real model is called;
# - records that a multimodal chat provider exists, which Astrolabe's
#   register() reads (AssistantCapabilities keeps it in step later).
#
# The agent toggle itself stays off: other specs (mcp-app-host.spec.ts) expect
# a stack without an agent. assistant-attachments.spec.ts turns it on for its
# own test and off again afterwards.
#
# Best effort: a failure here must not break the lane's other specs, and the
# attachment spec skips itself when the Assistant is missing.
set -uox pipefail

if [ "${EXTERNAL_IDP:-0}" = "1" ]; then
    # The external-IdP lane runs its own specs, none of them in the Assistant.
    echo "External-IdP lane: skipping the Assistant setup"
    exit 0
fi

major="$(php /var/www/html/occ status --output=json | php -r '$s = json_decode(stream_get_contents(STDIN), true); echo explode(".", (string)($s["versionstring"] ?? "0"))[0];')"
if [ "${major:-0}" -lt 35 ]; then
    echo "Nextcloud ${major}: no multimodal agent type, skipping the Assistant setup"
    exit 0
fi

fake=/opt/apps/astrolabe/tests/e2e/fake-multimodal-chat
if [ ! -d "$fake" ]; then
    echo "Fake chat app not found at $fake, skipping the Assistant setup"
    exit 0
fi
rm -rf /var/www/html/custom_apps/astrolabe_e2e_fake_chat
ln -sf "$fake" /var/www/html/custom_apps/astrolabe_e2e_fake_chat
php /var/www/html/occ app:enable astrolabe_e2e_fake_chat || { echo "Could not enable the fake chat app"; exit 0; }

if ! php /var/www/html/occ app:install assistant; then
    # Already installed, or the app store had no compatible release.
    php /var/www/html/occ app:enable assistant || { echo "Assistant not available, skipping"; exit 0; }
fi

php /var/www/html/occ config:app:set astrolabe agent_multimodal_chat_available --value=1 --type=boolean

echo "Assistant agent chat with attachments set up"
