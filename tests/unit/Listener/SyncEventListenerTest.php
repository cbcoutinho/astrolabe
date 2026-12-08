<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Listener;

use OCA\Astrolabe\BackgroundJob\SyncEventDeliveryJob;
use OCA\Astrolabe\Listener\SyncEventListener;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for SyncEventListener.
 *
 * The listener matches the fired event's class against enabled presets, so the
 * tests use the real OCP node event classes with a mocked Node (only getId() /
 * getPath() / getOwner() are exercised by getWebhookSerializable() + owner
 * resolution).
 */
final class SyncEventListenerTest extends TestCase {
	private IJobList&MockObject $jobList;
	private IUserSession&MockObject $userSession;
	private LoggerInterface&MockObject $logger;

	private const NOTE_PATH = '/admin/files/Notes/todo.md';
	private const NON_NOTE_PATH = '/admin/files/Documents/report.md';

	protected function setUp(): void {
		parent::setUp();
		$this->jobList = $this->createMock(IJobList::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	/** Build a listener with the given master-switch + enabled-preset config. */
	private function makeListener(bool $enabled, array $presets): SyncEventListener {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn($enabled);
		$appConfig->method('getValueString')->willReturn(json_encode($presets));
		return new SyncEventListener($this->jobList, $this->userSession, $appConfig, $this->logger);
	}

	private function nodeMock(int $id, string $path, ?string $ownerUid): Node&MockObject {
		$node = $this->createMock(Node::class);
		$node->method('getId')->willReturn($id);
		$node->method('getPath')->willReturn($path);
		if ($ownerUid !== null) {
			$owner = $this->createMock(IUser::class);
			$owner->method('getUID')->willReturn($ownerUid);
			$owner->method('getDisplayName')->willReturn($ownerUid);
			$node->method('getOwner')->willReturn($owner);
		} else {
			$node->method('getOwner')->willReturn(null);
		}
		return $node;
	}

	private function writtenEvent(string $path, ?string $ownerUid): NodeWrittenEvent {
		return new NodeWrittenEvent($this->nodeMock(42, $path, $ownerUid));
	}

	public function testIgnoresNonWebhookCompatibleEvent(): void {
		$this->jobList->expects($this->never())->method('add');
		$this->makeListener(true, ['notes_sync'])->handle($this->createMock(Event::class));
	}

	public function testDoesNothingWhenNativeSyncDisabled(): void {
		$this->jobList->expects($this->never())->method('add');
		$this->makeListener(false, ['notes_sync'])->handle($this->writtenEvent(self::NOTE_PATH, 'admin'));
	}

	public function testDoesNothingWhenNoPresetsEnabled(): void {
		$this->jobList->expects($this->never())->method('add');
		$this->makeListener(true, [])->handle($this->writtenEvent(self::NOTE_PATH, 'admin'));
	}

	public function testEnqueueFailureIsSwallowedNotPropagated(): void {
		// A failure enqueuing the delivery job must NOT bubble up into the
		// triggering file operation (that would turn a file save into a 500).
		$this->jobList->method('add')->willThrowException(new \RuntimeException('job store down'));
		$this->logger->expects($this->once())->method('warning');

		// The absence of an exception here IS the assertion.
		$this->makeListener(true, ['notes_sync'])->handle($this->writtenEvent(self::NOTE_PATH, 'admin'));
		$this->addToAssertionCount(1);
	}

	public function testEnqueuesWhenNotesFilterMatches(): void {
		$captured = null;
		$this->jobList->expects($this->once())
			->method('add')
			->with(SyncEventDeliveryJob::class, $this->callback(function ($arg) use (&$captured): bool {
				$captured = $arg;
				return true;
			}));

		$this->makeListener(true, ['notes_sync'])->handle($this->writtenEvent(self::NOTE_PATH, 'admin'));

		$this->assertIsArray($captured);
		$envelope = $captured[0];
		$this->assertSame(NodeWrittenEvent::class, $envelope['event']['class']);
		$this->assertSame(42, $envelope['event']['node']['id']);
		$this->assertSame('admin', $envelope['user']['uid']);
		$this->assertIsInt($envelope['time']);
		$this->assertNotSame($captured[1], ''); // a nonce is present
	}

	public function testDoesNotEnqueueWhenNotesFilterRejectsPath(): void {
		$this->jobList->expects($this->never())->method('add');
		$this->makeListener(true, ['notes_sync'])->handle($this->writtenEvent(self::NON_NOTE_PATH, 'admin'));
	}

	public function testAllFilesPresetMatchesAnyPath(): void {
		$this->jobList->expects($this->once())->method('add');
		// files_sync has empty filters ⇒ matches a non-Notes path too.
		$this->makeListener(true, ['files_sync'])->handle($this->writtenEvent(self::NON_NOTE_PATH, 'admin'));
	}

	public function testEnqueuesOnlyOnceWhenPresetsOverlap(): void {
		// Both notes_sync and files_sync cover NodeWrittenEvent; a Notes path
		// matches both, but only one delivery must be enqueued.
		$this->jobList->expects($this->once())->method('add');
		$this->makeListener(true, ['notes_sync', 'files_sync'])->handle($this->writtenEvent(self::NOTE_PATH, 'admin'));
	}

	public function testPrefersNodeOwnerOverSessionUser(): void {
		$sessionUser = $this->createMock(IUser::class);
		$sessionUser->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($sessionUser);

		$captured = null;
		$this->jobList->method('add')->willReturnCallback(function ($job, $arg) use (&$captured): void {
			$captured = $arg;
		});

		// Node owned by bob, edited in admin's session ⇒ envelope must attribute bob.
		$this->makeListener(true, ['files_sync'])->handle($this->writtenEvent(self::NON_NOTE_PATH, 'bob'));

		$this->assertSame('bob', $captured[0]['user']['uid']);
	}

	public function testFallsBackToPathUidWhenNoOwnerOrSession(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$captured = null;
		$this->jobList->method('add')->willReturnCallback(function ($job, $arg) use (&$captured): void {
			$captured = $arg;
		});

		$this->makeListener(true, ['files_sync'])->handle($this->writtenEvent('/carol/files/x.md', null));

		$this->assertSame('carol', $captured[0]['user']['uid']);
	}

	public function testSkipsWhenNoUserResolvable(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->jobList->expects($this->never())->method('add');
		// No owner, no session, and a path with no uid segment.
		$this->makeListener(true, ['files_sync'])->handle($this->writtenEvent('', null));
	}

	public function testBeforeDeleteEnvelopeCarriesNodeId(): void {
		$captured = null;
		$this->jobList->method('add')->willReturnCallback(function ($job, $arg) use (&$captured): void {
			$captured = $arg;
		});

		$event = new BeforeNodeDeletedEvent($this->nodeMock(99, self::NOTE_PATH, 'admin'));
		$this->makeListener(true, ['notes_sync'])->handle($event);

		$this->assertSame(BeforeNodeDeletedEvent::class, $captured[0]['event']['class']);
		$this->assertSame(99, $captured[0]['event']['node']['id']);
	}

	// --- Collectives (collectives_sync) ---------------------------------

	/** A page as a member sees it, under their own Collectives folder. */
	private const PAGE_PATH = '/dana/files/Collectives/Field Guide/Tide tables.md';

	/**
	 * A node on a Collectives mount, owned (as Collectives storage is) by
	 * someone other than the member editing it.
	 *
	 * @param 'provider'|'storage'|'none' $detect how the mount reveals itself
	 * @param int|null $collectiveId the mount's folder id; null = not readable
	 */
	private function pageNode(int $id, string $path, string $detect = 'provider', ?int $collectiveId = 7): Node&MockObject {
		$node = $this->nodeMock($id, $path, 'collective-storage-owner');
		if ($detect === 'provider' && $collectiveId !== null) {
			$mount = $this->createMock(CollectiveMountPointStub::class);
			$mount->method('getFolderId')->willReturn($collectiveId);
		} else {
			$mount = $this->createMock(IMountPoint::class);
		}
		$mount->method('getMountProvider')->willReturn($detect === 'provider' ? SyncEventListener::COLLECTIVES_MOUNT_PROVIDER : 'OC\Files\Mount\LocalHomeMountProvider');
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(
			static fn (string $class): bool => $detect === 'storage' && $class === SyncEventListener::COLLECTIVES_STORAGE,
		);
		$node->method('getMountPoint')->willReturn($mount);
		$node->method('getStorage')->willReturn($storage);
		return $node;
	}

	private function sessionAs(?string $uid): void {
		if ($uid === null) {
			$this->userSession->method('getUser')->willReturn(null);
			return;
		}
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);
	}

	/**
	 * Handle one event and return every envelope queued for it.
	 *
	 * @param list<string> $presets
	 * @return list<array<string, mixed>>
	 */
	private function deliveries(array $presets, Event $event): array {
		$envelopes = [];
		$this->jobList->method('add')->willReturnCallback(function (string $job, array $arg) use (&$envelopes): void {
			$this->assertSame(SyncEventDeliveryJob::class, $job);
			$envelopes[] = $arg[0];
		});
		$this->makeListener(true, $presets)->handle($event);
		return $envelopes;
	}

	/**
	 * The C5 node fields. Core's serializer adds more keys (type, mimetype,
	 * size, mtime) on some versions, so compare only id and path.
	 *
	 * @param array<string, mixed> $node
	 * @return array<string, mixed>
	 */
	private function idAndPath(array $node): array {
		return ['id' => $node['id'] ?? null, 'path' => $node['path'] ?? null];
	}

	public function testPageWriteIsMarkedWhenCollectivesPresetEnabled(): void {
		$this->sessionAs('dana');
		$envelopes = $this->deliveries(['collectives_sync'], new NodeWrittenEvent($this->pageNode(148, self::PAGE_PATH)));

		$this->assertCount(1, $envelopes);
		$this->assertSame(['source' => 'collectives', 'id' => 7], $envelopes[0]['event']['collective']);
		$this->assertSame(['id' => 148, 'path' => self::PAGE_PATH], $this->idAndPath($envelopes[0]['event']['node']));
		$this->assertSame(NodeWrittenEvent::class, $envelopes[0]['event']['class']);
	}

	public function testPageCreateIsMarkedWhenCollectivesPresetEnabled(): void {
		$this->sessionAs('dana');
		$envelopes = $this->deliveries(['collectives_sync'], new NodeCreatedEvent($this->pageNode(149, self::PAGE_PATH)));

		$this->assertCount(1, $envelopes);
		$this->assertSame('collectives', $envelopes[0]['event']['collective']['source']);
	}

	/** The storage-class fallback marks a node too, when the provider class does not match. */
	public function testStorageFallbackDetectsACollectivesMount(): void {
		$this->sessionAs('dana');
		$envelopes = $this->deliveries(['collectives_sync'], new NodeWrittenEvent($this->pageNode(148, self::PAGE_PATH, 'storage', null)));

		$this->assertCount(1, $envelopes);
		$this->assertSame(['source' => 'collectives'], $envelopes[0]['event']['collective']);
	}

	public function testPageWriteIsNotMarkedWhenCollectivesPresetDisabled(): void {
		$this->sessionAs('dana');
		$envelopes = $this->deliveries(['files_sync'], new NodeWrittenEvent($this->pageNode(148, self::PAGE_PATH)));

		$this->assertCount(1, $envelopes);
		$this->assertArrayNotHasKey('collective', $envelopes[0]['event']);
		// Unmarked, so owner-first resolution still applies.
		$this->assertSame('collective-storage-owner', $envelopes[0]['user']['uid']);
	}

	public function testOrdinaryStorageIsNeverMarked(): void {
		$this->sessionAs('dana');
		$envelopes = $this->deliveries(['collectives_sync', 'files_sync'], new NodeWrittenEvent($this->pageNode(42, self::NON_NOTE_PATH, 'none')));

		$this->assertCount(1, $envelopes);
		$this->assertArrayNotHasKey('collective', $envelopes[0]['event']);
	}

	public function testOrdinaryStorageWithOnlyCollectivesPresetQueuesNothing(): void {
		$this->sessionAs('dana');
		$this->assertSame([], $this->deliveries(['collectives_sync'], new NodeWrittenEvent($this->pageNode(42, self::NON_NOTE_PATH, 'none'))));
	}

	public function testCollectiveIdIsSetWhenReadable(): void {
		$this->sessionAs('dana');
		$envelopes = $this->deliveries(['collectives_sync'], new NodeWrittenEvent($this->pageNode(148, self::PAGE_PATH, 'provider', 31)));

		$this->assertSame(31, $envelopes[0]['event']['collective']['id']);
	}

	public function testCollectiveIdIsOmittedWhenNotReadable(): void {
		$this->sessionAs('dana');
		// A provider match on a mount without a folder id.
		$node = $this->nodeMock(148, self::PAGE_PATH, 'collective-storage-owner');
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getMountProvider')->willReturn(SyncEventListener::COLLECTIVES_MOUNT_PROVIDER);
		$node->method('getMountPoint')->willReturn($mount);
		$envelopes = $this->deliveries(['collectives_sync'], new NodeWrittenEvent($node));

		$this->assertSame(['source' => 'collectives'], $envelopes[0]['event']['collective']);
	}

	/** A folder id that is not a positive integer is never sent (C4: omitted, never 0). */
	public function testCollectiveIdIsOmittedWhenNotPositive(): void {
		$this->sessionAs('dana');
		$envelopes = $this->deliveries(['collectives_sync'], new NodeWrittenEvent($this->pageNode(148, self::PAGE_PATH, 'provider', 0)));

		$this->assertArrayNotHasKey('id', $envelopes[0]['event']['collective']);
	}

	public function testCollectiveIdReadFailureStillMarks(): void {
		$this->sessionAs('dana');
		$node = $this->nodeMock(148, self::PAGE_PATH, 'collective-storage-owner');
		$mount = $this->createMock(CollectiveMountPointStub::class);
		$mount->method('getMountProvider')->willReturn(SyncEventListener::COLLECTIVES_MOUNT_PROVIDER);
		$mount->method('getFolderId')->willThrowException(new \TypeError('folder id is null'));
		$node->method('getMountPoint')->willReturn($mount);
		$envelopes = $this->deliveries(['collectives_sync'], new NodeWrittenEvent($node));

		$this->assertSame(['source' => 'collectives'], $envelopes[0]['event']['collective']);
	}

	public function testMarkedEventUsesTheSessionUserNotTheStorageOwner(): void {
		$this->sessionAs('erin');
		$envelopes = $this->deliveries(['collectives_sync'], new NodeWrittenEvent($this->pageNode(148, self::PAGE_PATH)));

		$this->assertSame('erin', $envelopes[0]['user']['uid']);
	}

	public function testMarkedEventWithoutSessionUsesThePathUid(): void {
		$this->sessionAs(null);
		$envelopes = $this->deliveries(['collectives_sync'], new NodeWrittenEvent($this->pageNode(148, self::PAGE_PATH)));

		$this->assertSame('dana', $envelopes[0]['user']['uid']);
	}

	public function testUnmarkedEventKeepsOwnerFirstResolution(): void {
		$this->sessionAs('erin');
		$envelopes = $this->deliveries(['collectives_sync', 'files_sync'], new NodeWrittenEvent($this->nodeMock(42, self::NON_NOTE_PATH, 'bob')));

		$this->assertSame('bob', $envelopes[0]['user']['uid']);
	}

	public function testRenameIntoACollectiveIsDeliveredWithSourceAndTarget(): void {
		$this->sessionAs('dana');
		$source = $this->nodeMock(148, '/dana/files/Collectives/Field Guide/Tides.md', 'collective-storage-owner');
		$target = $this->pageNode(148, self::PAGE_PATH);
		$envelopes = $this->deliveries(['collectives_sync'], new NodeRenamedEvent($source, $target));

		$this->assertCount(1, $envelopes);
		$event = $envelopes[0]['event'];
		$this->assertSame(NodeRenamedEvent::class, $event['class']);
		$this->assertSame(['id' => 148, 'path' => '/dana/files/Collectives/Field Guide/Tides.md'], $this->idAndPath($event['source']));
		$this->assertSame(['id' => 148, 'path' => self::PAGE_PATH], $this->idAndPath($event['target']));
		$this->assertSame(['source' => 'collectives', 'id' => 7], $event['collective']);
		$this->assertSame('dana', $envelopes[0]['user']['uid']);
	}

	public function testRenameOutOfACollectiveQueuesNothing(): void {
		$this->sessionAs('dana');
		$source = $this->pageNode(148, self::PAGE_PATH);
		$target = $this->pageNode(148, '/dana/files/Documents/Tide tables.md', 'none');
		$this->assertSame([], $this->deliveries(['collectives_sync', 'files_sync'], new NodeRenamedEvent($source, $target)));
	}

	/** Deletes are left to the scanner: a delete on a Collectives mount is never marked. */
	public function testDeleteOnACollectivesMountIsNeverMarked(): void {
		$this->sessionAs('dana');
		$envelopes = $this->deliveries(['collectives_sync', 'files_sync'], new BeforeNodeDeletedEvent($this->pageNode(148, self::PAGE_PATH)));

		$this->assertCount(1, $envelopes); // files_sync still delivers it, unmarked
		$this->assertArrayNotHasKey('collective', $envelopes[0]['event']);
	}

	/**
	 * With files_sync and collectives_sync both enabled, a page write is
	 * delivered once, marked, whichever preset is listed first.
	 *
	 * @dataProvider overlappingPresetOrders
	 * @param list<string> $presets
	 */
	public function testOverlappingPresetsDeliverOneMarkedPageWrite(array $presets): void {
		$this->sessionAs('dana');
		$envelopes = $this->deliveries($presets, new NodeWrittenEvent($this->pageNode(148, self::PAGE_PATH)));

		$this->assertCount(1, $envelopes);
		$this->assertSame('collectives', $envelopes[0]['event']['collective']['source']);
	}

	/** @return iterable<string, array{list<string>}> */
	public static function overlappingPresetOrders(): iterable {
		yield 'files first' => [['files_sync', 'collectives_sync']];
		yield 'collectives first' => [['collectives_sync', 'files_sync']];
	}

	/** A failing mount lookup never escapes the listener; files_sync still delivers. */
	public function testDetectionFailureNeverThrows(): void {
		$this->sessionAs('dana');
		$node = $this->nodeMock(42, self::NON_NOTE_PATH, 'bob');
		$node->method('getMountPoint')->willThrowException(new \RuntimeException('mount gone'));
		$envelopes = $this->deliveries(['collectives_sync', 'files_sync'], new NodeWrittenEvent($node));

		$this->assertCount(1, $envelopes);
		$this->assertArrayNotHasKey('collective', $envelopes[0]['event']);
	}
}
