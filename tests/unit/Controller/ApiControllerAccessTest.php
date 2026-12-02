<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Controller;

use OCA\Astrolabe\Settings\Admin;
use OCP\Files\Node;
use OCP\IUser;

/**
 * Controller-level tests for the astrolabe-side access checks on the
 * search post-filter. Decisions are driven through the real DocumentAccessService wired
 * in the base fixture: SearchSources::isInstalled + IRootFolder::getById/get.
 */
final class ApiControllerAccessTest extends AbstractApiControllerTestCase {
	private function withUser(string $uid = 'alice'): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);
	}

	private function filesInstalled(): void {
		$this->searchSources->method('isInstalled')->willReturn(true);
	}

	// --- search post-filter ---------------------------------------------------

	public function testSearchDropsInaccessibleResultsAndAlignedCoords(): void {
		$this->filesInstalled();
		$this->appConfig->method('getValueBool')
			->with('astrolabe', Admin::SETTING_SHOW_VISUALIZATION, Admin::DEFAULT_SHOW_VISUALIZATION)
			->willReturn(true);
		$this->authenticateUserWithToken('alice', 'tok');

		// fileId 1 accessible, fileId 2 not.
		$this->userFolder->method('getById')->willReturnMap([
			[1, [$this->createMock(Node::class)]],
			[2, []],
		]);

		$this->client->method('search')->willReturn([
			'results' => [
				['doc_type' => 'file', 'id' => 1, 'metadata' => []],
				['doc_type' => 'file', 'id' => 2, 'metadata' => []],
			],
			'coordinates_3d' => [[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]],
			'algorithm_used' => 'hybrid',
			'total_documents' => 2,
		]);

		$data = $this->controller->search('anything', 'hybrid', 10, '', 'true')->getData();

		$this->assertCount(1, $data['results']);
		$this->assertSame(1, $data['results'][0]['id']);
		// The dropped result's coordinate is removed too, keeping the plot aligned.
		$this->assertCount(1, $data['coordinates_3d']);
		$this->assertSame([0.1, 0.2, 0.3], $data['coordinates_3d'][0]);
		// total_documents loses the dropped row (was 2 from MCP).
		$this->assertSame(1, $data['total_documents']);
	}

	public function testADroppedRowOnAPagedSearchKeepsTheTotalAcrossPages(): void {
		// An exact search pages by total_documents: one stale row on a page of
		// 2 out of 500 matches must leave 499, not 1, or paging stops here.
		$this->filesInstalled();
		$this->authenticateUserWithToken('alice', 'tok');
		$this->userFolder->method('getById')->willReturnMap([
			[1, [$this->createMock(Node::class)]],
			[2, []],
		]);
		$this->client->method('search')->willReturn([
			'results' => [
				['doc_type' => 'file', 'id' => 1, 'metadata' => []],
				['doc_type' => 'file', 'id' => 2, 'metadata' => []],
			],
			'algorithm_used' => 'exact',
			'total_documents' => 500,
		]);

		$data = $this->controller->search('anything', 'exact', 2)->getData();

		$this->assertCount(1, $data['results']);
		$this->assertSame(499, $data['total_documents']);
	}
}
