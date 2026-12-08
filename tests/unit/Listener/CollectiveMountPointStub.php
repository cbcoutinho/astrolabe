<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Listener;

use OCP\Files\Mount\IMountPoint;

/**
 * The shape of Collectives' CollectiveMountPoint as SyncEventListener reads
 * it: a mount point that also reports its collective's folder id. Lets the
 * tests mock that method without Collectives on the classpath.
 */
interface CollectiveMountPointStub extends IMountPoint {
	public function getFolderId(): int;
}
