<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Access;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Service\Access\AccessDecision;
use OCA\Astrolabe\Service\Access\FileAccessVerifier;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class FileAccessVerifierTest extends TestCase {
	use TestTrait;

	private IRootFolder&MockObject $rootFolder;
	private Folder&MockObject $userFolder;
	private FileAccessVerifier $verifier;

	protected function setUp(): void {
		parent::setUp();
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->userFolder = $this->createMock(Folder::class);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($this->userFolder);
		$this->verifier = new FileAccessVerifier($this->rootFolder, $this->createMock(LoggerInterface::class));
	}

	public function testHandlesFileAndNote(): void {
		$this->assertSame(['file', 'note'], $this->verifier->docTypes());
	}

	public function testAllowedWhenGetByIdReturnsNode(): void {
		$this->userFolder->method('getById')->with(42)->willReturn([$this->createMock(Node::class)]);
		$this->assertSame(AccessDecision::ALLOWED, $this->verifier->verify('alice', ['doc_type' => 'file', 'id' => 42]));
	}

	public function testDeniedWhenGetByIdEmpty(): void {
		// The staleness case: shared at index time, unshared since ⇒ no node ⇒ deny.
		$this->userFolder->method('getById')->with(42)->willReturn([]);
		$this->assertSame(AccessDecision::DENIED, $this->verifier->verify('alice', ['doc_type' => 'file', 'id' => 42]));
	}

	public function testNoteUsesFileIdToo(): void {
		$this->userFolder->method('getById')->with(7)->willReturn([$this->createMock(Node::class)]);
		$this->assertSame(AccessDecision::ALLOWED, $this->verifier->verify('alice', ['doc_type' => 'note', 'id' => '7']));
	}

	/**
	 * Without a path, any id that is not a positive number is denied, and no
	 * file lookup is made for it.
	 */
	public function testDeniedForAnyInvalidFileIdWithoutPath(): void {
		$this->forAll(Generators::oneOf(
			Generators::constant(0),
			Generators::neg(),
			Generators::elements('0', '-1', '0.5', '-0', ''),
			// Needed: PHP 8 treats padded strings such as " 5" as numeric.
			Generators::suchThat(static fn (string $s): bool => !is_numeric($s), PropertyGenerators::text()),
			Generators::constant(null),
			Generators::bool(),
			Generators::seq(Generators::pos()),
		))->then(function (mixed $id): void {
			// Counted rather than expects(never()): the verifier fails closed on
			// any exception, so it would swallow the mock's own failure.
			$lookups = 0;
			$userFolder = $this->createMock(Folder::class);
			$userFolder->method('getById')->willReturnCallback(function () use (&$lookups): array {
				$lookups++;
				return [$this->createMock(Node::class)];
			});
			$rootFolder = $this->createMock(IRootFolder::class);
			$rootFolder->method('getUserFolder')->willReturn($userFolder);
			$verifier = new FileAccessVerifier($rootFolder, $this->createMock(LoggerInterface::class));

			$this->assertSame(AccessDecision::DENIED, $verifier->verify('alice', ['doc_type' => 'file', 'id' => $id]), var_export($id, true));
			$this->assertSame(0, $lookups, var_export($id, true));
		});
	}

	public function testFailsClosedWhenGetByIdThrows(): void {
		$this->userFolder->method('getById')->willThrowException(new \RuntimeException('storage offline'));
		$this->assertSame(AccessDecision::DENIED, $this->verifier->verify('alice', ['doc_type' => 'file', 'id' => 42]));
	}

	public function testPathFallbackAllowedWhenNodeResolves(): void {
		$this->userFolder->expects($this->once())
			->method('get')
			->with('Documents/report.pdf')
			->willReturn($this->createMock(Node::class));
		$doc = ['doc_type' => 'file', 'metadata' => ['path' => '/remote.php/dav/files/alice/Documents/report.pdf']];
		$this->assertSame(AccessDecision::ALLOWED, $this->verifier->verify('alice', $doc));
	}

	public function testPathFallbackDeniedOnNotFound(): void {
		$this->userFolder->method('get')->willThrowException(new NotFoundException());
		$doc = ['doc_type' => 'file', 'metadata' => ['path' => 'files/alice/secret.pdf']];
		$this->assertSame(AccessDecision::DENIED, $this->verifier->verify('alice', $doc));
	}

	public function testDeniedWhenNeitherIdNorPath(): void {
		$this->assertSame(AccessDecision::DENIED, $this->verifier->verify('alice', ['doc_type' => 'file']));
	}

	public function testCanAccessPathNormalizesUidFilesPrefix(): void {
		$this->userFolder->expects($this->once())->method('get')->with('Notes/todo.md')->willReturn($this->createMock(Node::class));
		$this->assertSame(AccessDecision::ALLOWED, $this->verifier->canAccessPath('alice', '/alice/files/Notes/todo.md'));
	}

	public function testBothIdAndPathAllowedResolvesAllowed(): void {
		$this->userFolder->method('getById')->with(42)->willReturn([$this->createMock(Node::class)]);
		$this->userFolder->method('get')->willReturn($this->createMock(Node::class));
		$doc = ['doc_type' => 'file', 'id' => 42, 'metadata' => ['path' => '/alice/files/report.pdf']];
		$this->assertSame(AccessDecision::ALLOWED, $this->verifier->verify('alice', $doc));
	}

	public function testOwnedIdWithForeignPathIsDenied(): void {
		// The mismatch case: caller pairs a fileId they own with someone
		// else's path (the identifier actually served). Both must resolve ⇒ deny.
		$this->userFolder->method('getById')->with(42)->willReturn([$this->createMock(Node::class)]);
		$this->userFolder->method('get')->willThrowException(new NotFoundException());
		$doc = ['doc_type' => 'file', 'id' => 42, 'metadata' => ['path' => '/alice/files/someone-elses.pdf']];
		$this->assertSame(AccessDecision::DENIED, $this->verifier->verify('alice', $doc));
	}

	public function testForeignIdWithOwnedPathIsDenied(): void {
		$this->userFolder->method('getById')->with(99)->willReturn([]); // not accessible
		$this->userFolder->method('get')->willReturn($this->createMock(Node::class));
		$doc = ['doc_type' => 'file', 'id' => 99, 'metadata' => ['path' => '/alice/files/mine.pdf']];
		$this->assertSame(AccessDecision::DENIED, $this->verifier->verify('alice', $doc));
	}
}
