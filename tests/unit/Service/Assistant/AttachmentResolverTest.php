<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use Eris\Generators;
use Eris\TestTrait;
use OCA\Astrolabe\Db\AgentConversation;
use OCA\Astrolabe\Service\Assistant\AttachmentResolver;
use OCA\Astrolabe\Tests\Unit\Db\AgentConversationTest;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use OCP\Files\File;
use PHPUnit\Framework\TestCase;

/**
 * Reading the `input_attachments` slot, which arrives with the task input.
 */
final class AttachmentResolverTest extends TestCase {
	use TestTrait;

	/**
	 * Whatever the slot holds, reading it never fails and gives a list of at
	 * most ten distinct positive ids. A list of plain ids reads as those ids
	 * normalised.
	 */
	public function testReadingAnyAttachmentSlotNeverFails(): void {
		$this->forAll(Generators::oneOf(
			AgentConversationTest::mixedIds(),
			PropertyGenerators::text(),
			Generators::int(),
			Generators::elements(null, true, 1.5),
		))->withMaxSize(40)->then(function (mixed $slot): void {
			$ids = AttachmentResolver::fromInput(['input_attachments' => $slot]);

			$this->assertLessThanOrEqual(AgentConversation::MAX_FILES, count($ids));
			$this->assertSame(array_values(array_unique($ids)), $ids);
			foreach ($ids as $id) {
				$this->assertGreaterThan(0, $id);
			}
			$this->assertSame(
				is_array($slot)
					? AgentConversation::normaliseFileIds(array_map(
						static fn (mixed $v): mixed => is_int($v) || is_string($v) ? $v : null,
						$slot,
					))
					: [],
				$ids,
			);
		});
	}

	/** Core hands a synchronous provider File objects; their ids are read. */
	public function testFileObjectsReadAsTheirIds(): void {
		$first = $this->createMock(File::class);
		$first->method('getId')->willReturn(7);
		$second = $this->createMock(File::class);
		$second->method('getId')->willReturn(9);

		$this->assertSame([7, 9], AttachmentResolver::fromInput(['input_attachments' => [$first, $second]]));
		$this->assertSame([7], AttachmentResolver::fromInput(['input_attachments' => $first]));
		$this->assertSame([], AttachmentResolver::fromInput([]));
	}
}
