<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Service\Mcp;

use Mcp\Schema\Extension\AbstractExtension;
use Mcp\Schema\Extension\ExtensionIdentifier;

/**
 * The client opt-in `nextcloud-mcp/confirm-writes`: the server then asks
 * before each built-in write it marks with `nextcloud-mcp/confirmation`,
 * and refuses the write when it cannot ask. The settings are an empty object;
 * the server reads only whether the key is present.
 *
 * Declared only together with form elicitation ({@see McpClientFactory::configure()}),
 * on Assistant connections. Only referenced after the SDK is loadable.
 */
final class ConfirmWritesExtension extends AbstractExtension {
	public const EXTENSION_ID = 'nextcloud-mcp/confirm-writes';

	#[\Override]
	public function getId(): ExtensionIdentifier {
		return new ExtensionIdentifier(self::EXTENSION_ID);
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function getCapabilities(): array {
		return [];
	}
}
