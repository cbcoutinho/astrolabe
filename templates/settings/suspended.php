<?php
/**
 * Shown on the personal settings page when the hosting gateway reports the
 * hosted MCP server as suspended. Not a connectivity problem, so unlike
 * error.php it has no details and no troubleshooting steps.
 *
 * @var array $_ Template parameters
 * @var string $_['message'] Translated message for the user
 */
?>

<div class="mcp-settings-error">
	<div class="notecard notecard-warning">
		<p><?php p($_['message']); ?></p>
	</div>
</div>
