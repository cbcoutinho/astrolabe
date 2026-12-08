<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\McpApp;

use Eris\Generators;
use Eris\TestTrait;
use Mcp\Client\Client;
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Schema\Result\ReadResourceResult;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use OCA\Astrolabe\Service\Mcp\McpClientFactory;
use OCA\Astrolabe\Service\McpApp\ViewTools;
use OCA\Astrolabe\Tests\Unit\PropertyGenerators;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;

/**
 * Which tools a view may call, from what the MCP server publishes: the tool's
 * ui binding and visibility, its scopes, and whether it writes.
 */
final class ViewToolsTest extends TestCase {
	use TestTrait;

	private const URI = 'ui://nextcloud-mcp/document-viewer.html';

	/** @param array<string, mixed> $meta */
	private static function tool(string $name, array $meta, ?bool $readOnly = true, ?string $title = null): Tool {
		return new Tool($name, $title, ['type' => 'object'], null, new ToolAnnotations(readOnlyHint: $readOnly), null, $meta);
	}

	/** @param list<string> $scopes */
	private static function viewerMeta(array $scopes, ?array $visibility = ['app'], string $uri = self::URI): array {
		$ui = ['resourceUri' => $uri];
		if ($visibility !== null) {
			$ui['visibility'] = $visibility;
		}
		return ['ui' => $ui, ViewTools::SCOPES_META_KEY => $scopes];
	}

	public function testKeepsTheViewsAppToolsWithTheirScopesAndWhetherTheyWrite(): void {
		$tools = ViewTools::fromListing([
			self::tool('open_document', self::viewerMeta(['files.read'], null)),
			self::tool('preview_changes', self::viewerMeta(['files.read'])),
			self::tool('apply_changes', self::viewerMeta(['files.read', 'files.write']), null, 'Save a Changed Copy'),
		], self::URI);

		$this->assertSame([
			// No title published: the host falls back to the name.
			'open_document' => ['scopes' => 'files.read', 'write' => false, 'title' => 'open_document', 'params' => []],
			'preview_changes' => ['scopes' => 'files.read', 'write' => false, 'title' => 'preview_changes', 'params' => []],
			// No readOnlyHint is not "read-only": the host confirms it.
			'apply_changes' => ['scopes' => 'files.read files.write', 'write' => true, 'title' => 'Save a Changed Copy', 'params' => []],
		], $tools);
	}

	public function testKeepsTheArgumentNamesThePageProbes(): void {
		$paged = new Tool('read_document_bytes', null, ['type' => 'object', 'properties' => [
			'file_id' => ['type' => 'integer'],
			'offset' => ['type' => 'integer'],
			'length' => ['type' => 'integer'],
		]], null, new ToolAnnotations(readOnlyHint: true), null, self::viewerMeta(['files.read']));

		$tools = ViewTools::fromListing([$paged, self::tool('open_document', self::viewerMeta(['files.read']))], self::URI);

		$this->assertSame(['file_id', 'offset', 'length'], $tools['read_document_bytes']['params']);
		// No properties published: nothing to probe.
		$this->assertSame([], $tools['open_document']['params']);
	}

	/** open_record's doc_type enum is how the page learns which records the server opens. */
	public function testKeepsTheEnumsOfTheArguments(): void {
		$record = new Tool('open_record', null, ['type' => 'object', 'properties' => [
			'doc_type' => ['type' => 'string', 'enum' => ['note', 'deck_card', 'collective_page', 'note', 'bad value', 42, str_repeat('x', 65)]],
			'doc_id' => ['type' => 'string'],
			'has space' => ['type' => 'string', 'enum' => ['a']],
			'mode' => ['type' => 'string', 'enum' => 'not-a-list'],
		]], null, new ToolAnnotations(readOnlyHint: true), null, self::viewerMeta(['notes.read', 'collectives.read']));

		$tools = ViewTools::fromListing([$record], self::URI);

		$this->assertSame(['doc_type' => ['note', 'deck_card', 'collective_page']], $tools['open_record']['enums']);
		$this->assertTrue(ViewTools::isEntries($tools));
	}

	public function testAToolWithoutEnumsHasNoEnumsKey(): void {
		$tools = ViewTools::fromListing([self::tool('open_document', self::viewerMeta(['files.read']))], self::URI);
		$this->assertArrayNotHasKey('enums', $tools['open_document']);
	}

	public function testEnumValuesAreCappedInCount(): void {
		$values = array_map(static fn (int $i): string => "v$i", range(1, 40));
		$tool = new Tool('t', null, ['type' => 'object', 'properties' => ['kind' => ['enum' => $values]]], null, new ToolAnnotations(readOnlyHint: true), null, self::viewerMeta(['files.read']));
		$this->assertCount(32, ViewTools::fromListing([$tool], self::URI)['t']['enums']['kind']);
	}

	public function testIsEntriesChecksTheEnumsShape(): void {
		$entry = ['scopes' => 'files.read', 'write' => false, 'title' => 'T', 'params' => []];
		$this->assertTrue(ViewTools::isEntries(['t' => $entry + ['enums' => ['doc_type' => ['note']]]]));
		$this->assertFalse(ViewTools::isEntries(['t' => $entry + ['enums' => 'note']]));
		$this->assertFalse(ViewTools::isEntries(['t' => $entry + ['enums' => ['doc_type' => [1]]]]));
		$this->assertFalse(ViewTools::isEntries(['t' => $entry + ['enums' => [['note']]]]));
	}

	public function testArgumentNamesAreOnlyWellFormedNamesCappedInCount(): void {
		$properties = ['ok_1' => [], 'has space' => [], '' => [], '7' => [], str_repeat('a', 65) => [], 'x.y' => []];
		for ($i = 0; $i < 40; $i++) {
			$properties["p$i"] = [];
		}
		$tool = new Tool('t', null, ['type' => 'object', 'properties' => $properties], null, new ToolAnnotations(readOnlyHint: true), null, self::viewerMeta(['files.read']));

		$params = ViewTools::fromListing([$tool], self::URI)['t']['params'];

		$this->assertSame('ok_1', $params[0]);
		$this->assertCount(32, $params);
		$this->assertSame([], array_values(array_filter($params, static fn (string $p): bool => preg_match('/^[A-Za-z_]\w{0,63}\z/', $p) !== 1)));
	}

	public function testLeavesOutEverythingTheViewMayNotCall(): void {
		$tools = ViewTools::fromListing([
			self::tool('nc_webdav_delete_resource', [], false),
			self::tool('model_only', self::viewerMeta(['files.read'], ['model'])),
			self::tool('other_view', self::viewerMeta(['files.read'], ['app'], 'ui://other/view.html')),
			self::tool('no_scopes', ['ui' => ['resourceUri' => self::URI, 'visibility' => ['app']]]),
			self::tool('bad_scope', self::viewerMeta(['files.read', 'files.read openid'])),
		], self::URI);

		$this->assertSame([], $tools);
	}

	public function testScopesAreAllOrNothing(): void {
		$this->assertSame('files.read files.write', ViewTools::scopes([ViewTools::SCOPES_META_KEY => ['files.read', 'files.write', 'files.read']]));
		foreach ([null, [], [ViewTools::SCOPES_META_KEY => []], [ViewTools::SCOPES_META_KEY => 'files.read'],
			[ViewTools::SCOPES_META_KEY => ['files.read', 7]], [ViewTools::SCOPES_META_KEY => ["files.read\n"]]] as $meta) {
			$this->assertSame('', ViewTools::scopes($meta), var_export($meta, true));
		}
	}

	public function testScopesForWidensOnlyEachViewsLaunchTool(): void {
		$entry = static fn (string $scopes): array => ['scopes' => $scopes, 'write' => false, 'title' => 't', 'params' => []];
		$document = [
			'open_document' => $entry('files.read'),
			'preview_changes' => $entry('files.read'),
			'apply_changes' => $entry('files.read files.write'),
		];
		$record = ['open_record' => $entry('notes.read deck.read'), 'other' => $entry('notes.read notes.write')];

		$this->assertSame('files.read files.write', ViewTools::scopesFor($document, ViewTools::DOCUMENT_VIEWER_URI, 'open_document'));
		$this->assertSame('files.read', ViewTools::scopesFor($document, ViewTools::DOCUMENT_VIEWER_URI, 'preview_changes'));
		$this->assertSame('files.read files.write', ViewTools::scopesFor($document, ViewTools::DOCUMENT_VIEWER_URI, 'apply_changes'));
		$this->assertSame('notes.read deck.read notes.write', ViewTools::scopesFor($record, ViewTools::RECORD_VIEWER_URI, 'open_record'));
		// Without files.write the listing has no apply_changes: read-only.
		unset($document['apply_changes']);
		$this->assertSame('files.read', ViewTools::scopesFor($document, ViewTools::DOCUMENT_VIEWER_URI, 'open_document'));
		// Not this view's launch tool, or not listed at all.
		$this->assertSame('files.read', ViewTools::scopesFor($document, 'ui://nextcloud-mcp/other.html', 'open_document'));
		$this->assertSame('', ViewTools::scopesFor($document, ViewTools::DOCUMENT_VIEWER_URI, 'open_record'));
	}

	/**
	 * Whatever the server publishes, the minted scope list is space-separated
	 * well-formed scopes: no whitespace, quote or separator gets in from input.
	 * It is all or nothing: one malformed entry and nothing is minted.
	 */
	public function testScopesNeverCarryAnythingButWellFormedScopes(): void {
		$alphabet = ['a', 'z', '_', '0', '.', ' ', "\n", "\t", '"', ';', 'files.read', 'files.write'];
		// Mostly valid scopes, so the all-valid branch is reached, plus near-misses.
		$scope = Generators::frequency(
			[4, Generators::elements('files.read', 'files.write', 'notes.read', 'shopping_list.read')],
			[1, PropertyGenerators::text($alphabet)],
			[1, Generators::map(static fn (string $s): string => 'files.read' . $s, PropertyGenerators::text($alphabet))],
		);
		$this->forAll(Generators::seq($scope))->withMaxSize(6)
			->then(function (array $published): void {
				$scopes = ViewTools::scopes([ViewTools::SCOPES_META_KEY => $published]);
				$wellFormed = static fn (string $s): bool => preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D', $s) === 1;
				$expected = $published !== [] && count(array_filter($published, $wellFormed)) === count($published)
					? implode(' ', array_values(array_unique($published)))
					: '';
				$this->assertSame($expected, $scopes);
			});
	}

	public function testListsWithTheScopesTheResourcePublishesAndCachesTheResult(): void {
		$client = $this->createMock(Client::class);
		$client->expects($this->once())->method('readResource')->with(self::URI)->willReturn(new ReadResourceResult([
			new TextResourceContents(self::URI, 'text/html;profile=mcp-app', '<p>', [ViewTools::SCOPES_META_KEY => ['files.read', 'files.write']]),
		]));
		$client->expects($this->once())->method('listTools')->willReturn(new ListToolsResult([
			self::tool('preview_changes', self::viewerMeta(['files.read'])),
		]));
		$minted = [];
		$factory = $this->createMock(McpClientFactory::class);
		$factory->method('connect')->willReturnCallback(function (string $uid, string $scopes) use (&$minted, $client): Client {
			$minted[] = $scopes;
			return $client;
		});
		$viewTools = new ViewTools($factory, $this->arrayCacheFactory());

		$first = $viewTools->forView('alice', self::URI);
		$second = $viewTools->forView('alice', self::URI);

		// The resource needs no scope; the listing asks for the published union.
		$this->assertSame(['', 'files.read files.write'], $minted);
		$this->assertSame(['preview_changes' => ['scopes' => 'files.read', 'write' => false, 'title' => 'preview_changes', 'params' => []]], $first);
		$this->assertSame($first, $second);
		$this->assertSame([300], $this->ttls);
	}

	public function testAResourceWithoutScopesOffersNoToolsAndIsCachedOnlyBriefly(): void {
		$client = $this->createMock(Client::class);
		$client->method('readResource')
			->willReturn(new ReadResourceResult([new TextResourceContents(self::URI, 'text/html', '<p>')]));
		$client->expects($this->never())->method('listTools');
		$factory = $this->createMock(McpClientFactory::class);
		$factory->method('connect')->willReturn($client);

		$this->assertSame([], (new ViewTools($factory, $this->arrayCacheFactory()))->forView('alice', self::URI));
		// An older server: its upgrade shows up within seconds, not minutes.
		$this->assertSame([30], $this->ttls);
	}

	public function testAToolTitleIsCappedForTheConfirmation(): void {
		$tools = ViewTools::fromListing([
			self::tool('apply_changes', self::viewerMeta(['files.write']), false, str_repeat('é', 200)),
		], self::URI);

		$this->assertSame(str_repeat('é', 80), $tools['apply_changes']['title']);
	}

	public function testATitleFallsBackToTheAnnotationTitleThenTheName(): void {
		$annotated = new Tool('b', '', ['type' => 'object'], null, new ToolAnnotations(title: 'From annotations', readOnlyHint: true), null, self::viewerMeta(['files.read']));
		$tools = ViewTools::fromListing([
			self::tool('a', self::viewerMeta(['files.read']), true, 'Own title'),
			$annotated,
			self::tool('c', self::viewerMeta(['files.read']), true, ''),
		], self::URI);

		$this->assertSame(['Own title', 'From annotations', 'c'], array_column($tools, 'title'));
	}

	public function testACachedEntryOfAnotherShapeIsLookedUpAgain(): void {
		$client = $this->createMock(Client::class);
		$client->expects($this->once())->method('readResource')
			->willReturn(new ReadResourceResult([new TextResourceContents(self::URI, 'text/html', '<p>')]));
		$factory = $this->createMock(McpClientFactory::class);
		$factory->method('connect')->willReturn($client);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(['open_document' => ['scopes' => 'files.read']]);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$this->assertSame([], (new ViewTools($factory, $cacheFactory))->forView('alice', self::URI));
	}

	public function testIsEntriesAcceptsOnlyWhatForViewReturns(): void {
		$this->assertTrue(ViewTools::isEntries([]));
		$this->assertTrue(ViewTools::isEntries(['t' => ['scopes' => 'files.read', 'write' => false, 'title' => 'T', 'params' => []]]));
		$this->assertFalse(ViewTools::isEntries('x'));
		$this->assertFalse(ViewTools::isEntries([['scopes' => 'files.read', 'write' => false, 'title' => 'T', 'params' => []]]));
		$this->assertFalse(ViewTools::isEntries(['t' => ['scopes' => 'files.read', 'write' => 'no', 'title' => 'T', 'params' => []]]));
		// The v1 shape, without argument names, is looked up again.
		$this->assertFalse(ViewTools::isEntries(['t' => ['scopes' => 'files.read', 'write' => false, 'title' => 'T']]));
		$this->assertFalse(ViewTools::isEntries(['t' => ['scopes' => 'files.read', 'write' => false, 'title' => 'T', 'params' => ['a' => 'b']]]));
		$this->assertFalse(ViewTools::isEntries(['t' => ['scopes' => 'files.read', 'write' => false, 'title' => 'T', 'params' => [1]]]));
	}

	/** @var list<int> TTLs the cache was written with. */
	private array $ttls = [];

	private function arrayCacheFactory(): ICacheFactory {
		$store = [];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static function (string $key) use (&$store): mixed {
			return $store[$key] ?? null;
		});
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value, int $ttl = 0) use (&$store): bool {
			$store[$key] = $value;
			$this->ttls[] = $ttl;
			return true;
		});
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);
		return $factory;
	}
}
