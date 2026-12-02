<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use OCA\Astrolabe\Service\Assistant\ScratchImageStore;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The sweep that removes what the summary tier left in users' storage.
 */
final class ScratchImageStoreTest extends TestCase {
	private Folder&MockObject $userFolder;
	private ScratchImageStore $store;

	protected function setUp(): void {
		parent::setUp();
		$rootFolder = $this->createMock(IRootFolder::class);
		$this->userFolder = $this->createMock(Folder::class);
		$rootFolder->method('getUserFolder')->willReturn($this->userFolder);
		$this->store = new ScratchImageStore($rootFolder, $this->createMock(LoggerInterface::class));
	}

	public function testSweepOnlyRemovesBatchesPastTheCutoff(): void {
		$fresh = $this->createMock(Node::class);
		$fresh->method('getMTime')->willReturn(time() - 60);
		$fresh->expects($this->never())->method('delete');

		$stale = $this->createMock(Node::class);
		$stale->method('getMTime')->willReturn(time() - 90000);
		$stale->expects($this->once())->method('delete');

		$scratchRoot = $this->createMock(Folder::class);
		$scratchRoot->method('getDirectoryListing')->willReturn([$fresh, $stale]);
		$this->userFolder->method('nodeExists')->with(ScratchImageStore::SCRATCH_DIR)->willReturn(true);
		$this->userFolder->method('get')->with(ScratchImageStore::SCRATCH_DIR)->willReturn($scratchRoot);

		$this->assertSame(1, $this->store->sweep('alice', 24 * 3600));
	}

	public function testSweepIsANoopWhenNothingWasEverStaged(): void {
		$this->userFolder->method('nodeExists')->willReturn(false);

		$this->assertSame(0, $this->store->sweep('alice', 24 * 3600));
	}

	/** A user whose storage is unavailable must not fail the whole sweep for everyone else. */
	public function testSweepSwallowsStorageFailures(): void {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willThrowException(new NotFoundException('no home'));
		$store = new ScratchImageStore($rootFolder, $this->createMock(LoggerInterface::class));

		$this->assertSame(0, $store->sweep('alice', 24 * 3600));
	}

	/** A file where the folder should be is not swept. */
	public function testSweepIgnoresAScratchPathThatIsNotAFolder(): void {
		$this->userFolder->method('nodeExists')->willReturn(true);
		$this->userFolder->method('get')->willReturn($this->createMock(Node::class));

		$this->assertSame(0, $this->store->sweep('alice', 24 * 3600));
	}
}
