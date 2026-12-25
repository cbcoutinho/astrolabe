<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\McpApp;

use Eris\Generators;
use Eris\TestTrait;
use Mcp\Client\Client;
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\Result\ListResourcesResult;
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
use Psr\Log\LoggerInterface;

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

	public function testOnlyAToolThatDeclaresItChangesRecordsNeedsNoConfirmation(): void {
		$meta = self::viewerMeta(['files.read']);
		$tools = ViewTools::fromListing([
			self::tool('record', $meta + [ViewTools::EFFECT_META_KEY => 'record'], false),
			self::tool('copy', $meta + [ViewTools::EFFECT_META_KEY => 'copy'], false),
			self::tool('in_place', $meta + [ViewTools::EFFECT_META_KEY => 'in_place'], false),
		], self::URI);

		$this->assertSame(['record' => false, 'copy' => true, 'in_place' => true], array_map(static fn (array $tool): bool => $tool['write'], $tools));

		// Only that exact value: anything else still asks.
		foreach (['Record', true, ['record'], null] as $effect) {
			$tool = ViewTools::fromListing([self::tool('t', $meta + [ViewTools::EFFECT_META_KEY => $effect], false)], self::URI)['t'];
			$this->assertTrue($tool['write'], var_export($effect, true));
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
		$viewTools = new ViewTools($factory, $this->arrayCacheFactory(), $this->createMock(LoggerInterface::class));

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

		$this->assertSame([], (new ViewTools($factory, $this->arrayCacheFactory(), $this->createMock(LoggerInterface::class)))->forView('alice', self::URI));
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

		$this->assertSame([], (new ViewTools($factory, $cacheFactory, $this->createMock(LoggerInterface::class)))->forView('alice', self::URI));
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

	private const SAR_URI = 'ui://sar/redaction-viewer.html';
	private const LAUNCH = ['placement' => 'file_action', 'label' => 'Redact', 'icon' => 'shield-lock-outline', 'applies_to' => ['mime_types' => ['application/pdf']]];

	public function testKeepsAPublishedLaunchOnTheToolThatPublishesIt(): void {
		$tools = ViewTools::fromListing([
			self::tool('sar_open_redaction', [...self::viewerMeta(['files.read'], null, self::SAR_URI), ViewTools::LAUNCH_META_KEY => self::LAUNCH]),
			self::tool('sar_preview_changes', self::viewerMeta(['files.read'], ['app'], self::SAR_URI)),
		], self::SAR_URI);

		$this->assertSame(['placement' => 'file_action', 'label' => 'Redact', 'icon' => 'shield-lock-outline', 'mime_types' => ['application/pdf']], $tools['sar_open_redaction']['launch']);
		$this->assertArrayNotHasKey('launch', $tools['sar_preview_changes']);
		$this->assertTrue(ViewTools::isEntries($tools));
		$this->assertFalse(ViewTools::isEntries(['t' => [...$tools['sar_preview_changes'], 'launch' => ['placement' => 'file_action']]]));
	}

	public function testAMalformedLaunchIsNotOffered(): void {
		// Each near-miss differs from a valid launch in one field.
		$bad = [
			['placement' => 'record_action'], ['placement' => 'Navigation'], ['placement' => null],
			['label' => ''], ['label' => str_repeat('x', 41)], ['label' => "Re\ndact"], ['label' => '<b>Redact</b>'], ['label' => 7],
			['applies_to' => ['mime_types' => 'application/pdf']], ['applies_to' => ['mime_types' => ['application/pdf ']]],
			['applies_to' => ['mime_types' => ['APPLICATION/PDF']]], ['applies_to' => ['mime_types' => ['pdf']]],
		];
		foreach ($bad as $change) {
			$this->assertNull(ViewTools::launch([ViewTools::LAUNCH_META_KEY => [...self::LAUNCH, ...$change]]), json_encode($change));
		}
		$this->assertNull(ViewTools::launch(null));
		$this->assertNull(ViewTools::launch([ViewTools::LAUNCH_META_KEY => 'file_action']));
		// No MIME types: kept, and it applies to no file.
		$this->assertSame([], ViewTools::launch([ViewTools::LAUNCH_META_KEY => ['placement' => 'file_action', 'label' => 'Go']])['mime_types']);
	}

	public function testANavigationLaunchIsOfferedWithNoFileTypes(): void {
		$launch = ViewTools::launch([ViewTools::LAUNCH_META_KEY => [
			'placement' => 'navigation', 'label' => 'Example', 'icon' => 'puzzle-outline',
			// Not a navigation filter: ignored rather than applied.
			'applies_to' => ['mime_types' => ['application/pdf']],
		]]);

		$this->assertSame(['placement' => 'navigation', 'label' => 'Example', 'icon' => 'puzzle-outline', 'mime_types' => []], $launch);
	}

	/** A malformed icon is dropped, not the launch: the page shows its default icon. */
	public function testAMalformedIconFallsBackToNone(): void {
		foreach (['https://x.test/i.svg', '<svg/>', 'Puzzle', 'puzzle_outline', 'puzzle-', '-puzzle', '', str_repeat('a', 65), 7, null] as $icon) {
			$launch = ViewTools::launch([ViewTools::LAUNCH_META_KEY => [...self::LAUNCH, 'icon' => $icon]]);
			$this->assertSame('', $launch['icon'] ?? 'dropped', json_encode($icon));
		}
		$withoutIcon = self::LAUNCH;
		unset($withoutIcon['icon']);
		$this->assertSame('', ViewTools::launch([ViewTools::LAUNCH_META_KEY => $withoutIcon])['icon'] ?? 'dropped');
	}

	/**
	 * A label is offered only as plain text of 1-40 characters: whatever the
	 * server publishes, no control character or angle bracket gets through.
	 */
	public function testALaunchLabelIsOnlyEverPlainText(): void {
		$alphabet = ['a', 'Z', ' ', 'é', '<', '>', "\n", "\t", "\0", '"', 'Redact'];
		$this->forAll(Generators::frequency(
			[3, Generators::elements('Redact', 'Open for redaction', str_repeat('a', 40))],
			[2, PropertyGenerators::text($alphabet)],
		))->then(function (string $label): void {
			$launch = ViewTools::launch([ViewTools::LAUNCH_META_KEY => [...self::LAUNCH, 'label' => $label]]);
			$plain = preg_match('/^[^\x00-\x1f<>]{1,40}$/uD', $label) === 1;
			$this->assertSame($plain ? $label : null, $launch['label'] ?? null);
		});
	}

	public function testScopesForWidensAToolThatPublishesALaunch(): void {
		$entry = static fn (string $scopes, bool $launch = false): array => ['scopes' => $scopes, 'write' => false, 'title' => 't', 'params' => []]
			+ ($launch ? ['launch' => ['placement' => 'file_action', 'label' => 'Redact', 'icon' => '', 'mime_types' => []]] : []);
		$sar = ['sar_open_redaction' => $entry('files.read', true), 'sar_apply_changes' => $entry('files.read files.write')];

		$this->assertSame('files.read files.write', ViewTools::scopesFor($sar, self::SAR_URI, 'sar_open_redaction'));
		$this->assertSame('files.read files.write', ViewTools::scopesFor($sar, self::SAR_URI, 'sar_apply_changes'));
		unset($sar['sar_open_redaction']['launch']);
		$this->assertSame('files.read', ViewTools::scopesFor($sar, self::SAR_URI, 'sar_open_redaction'));
	}

	public function testLaunchEntriesListsEachOtherViewWithScopesAndKeepsItsLaunchTool(): void {
		$scoped = [ViewTools::SCOPES_META_KEY => ['files.read']];
		$client = $this->createMock(Client::class);
		$client->method('listResources')->willReturn(new ListResourcesResult([
			new ResourceDefinition(ViewTools::DOCUMENT_VIEWER_URI, 'doc', meta: $scoped),
			new ResourceDefinition(self::SAR_URI, 'sar', meta: $scoped),
			new ResourceDefinition('ui://other/unscoped.html', 'unscoped'),
			new ResourceDefinition('nc://capabilities', 'caps', meta: $scoped),
		]));
		$client->expects($this->once())->method('readResource')->with(self::SAR_URI)->willReturn(new ReadResourceResult([
			new TextResourceContents(self::SAR_URI, 'text/html;profile=mcp-app', '<p>', $scoped),
		]));
		$client->method('listTools')->willReturn(new ListToolsResult([
			self::tool('sar_open_redaction', [...self::viewerMeta(['files.read'], null, self::SAR_URI), ViewTools::LAUNCH_META_KEY => self::LAUNCH]),
			self::tool('sar_read_document_bytes', self::viewerMeta(['files.read'], ['app'], self::SAR_URI)),
		]));
		$factory = $this->createMock(McpClientFactory::class);
		$factory->method('connect')->willReturn($client);

		$this->assertSame([[
			'uri' => self::SAR_URI, 'tool' => 'sar_open_redaction',
			'placement' => 'file_action', 'label' => 'Redact', 'icon' => 'shield-lock-outline', 'mime_types' => ['application/pdf'], 'params' => [],
		]], (new ViewTools($factory, $this->arrayCacheFactory(), $this->createMock(LoggerInterface::class)))->launchEntries('alice'));
	}

	public function testLaunchEntriesSkipsAViewWhoseListingFails(): void {
		$scoped = [ViewTools::SCOPES_META_KEY => ['files.read']];
		$broken = 'ui://broken/view.html';
		$client = $this->createMock(Client::class);
		$client->method('listResources')->willReturn(new ListResourcesResult([
			new ResourceDefinition($broken, 'broken', meta: $scoped),
			new ResourceDefinition(self::SAR_URI, 'sar', meta: $scoped),
		]));
		$client->method('readResource')->willReturnCallback(static fn (string $uri): ReadResourceResult => $uri === $broken
			? throw new \RuntimeException('boom')
			: new ReadResourceResult([new TextResourceContents(self::SAR_URI, 'text/html;profile=mcp-app', '<p>', $scoped)]));
		$client->method('listTools')->willReturn(new ListToolsResult([
			self::tool('sar_open_redaction', [...self::viewerMeta(['files.read'], null, self::SAR_URI), ViewTools::LAUNCH_META_KEY => self::LAUNCH]),
		]));
		$factory = $this->createMock(McpClientFactory::class);
		$factory->method('connect')->willReturn($client);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->anything(), $this->callback(static fn (array $c): bool => $c['uri'] === $broken));

		$entries = (new ViewTools($factory, $this->arrayCacheFactory(), $logger))->launchEntries('alice');

		$this->assertSame(['sar_open_redaction'], array_column($entries, 'tool'));
	}

	private const EXAMPLE_URI = 'ui://example/home.html';
	private const NAV_LAUNCH = ['placement' => 'navigation', 'label' => 'Example', 'icon' => 'puzzle-outline'];

	/**
	 * A tool the server publishes as view-callable without opening a view:
	 * no `ui.resourceUri`, the views in `nextcloud-mcp/views`.
	 *
	 * @param list<string> $scopes
	 * @return array<string, mixed>
	 */
	private static function markedMeta(array $scopes, mixed $views = [self::EXAMPLE_URI], ?array $visibility = null): array {
		$meta = [ViewTools::VIEWS_META_KEY => $views, ViewTools::SCOPES_META_KEY => $scopes, ViewTools::EFFECT_META_KEY => 'read'];
		if ($visibility !== null) {
			$meta['ui'] = ['visibility' => $visibility];
		}
		return $meta;
	}

	public function testKeepsAToolMarkedForTheViewBesideItsBoundTools(): void {
		$tools = ViewTools::fromListing([
			self::tool('example_home', [...self::viewerMeta(['example.read'], null, self::EXAMPLE_URI), ViewTools::LAUNCH_META_KEY => self::NAV_LAUNCH]),
			self::tool('example_ping', self::markedMeta(['example.read'])),
			self::tool('example_both', self::markedMeta(['example.read'], ['ui://example/other.html', self::EXAMPLE_URI], ['model', 'app'])),
		], self::EXAMPLE_URI);

		$this->assertSame(['example_home', 'example_ping', 'example_both'], array_keys($tools));
		$this->assertSame(['scopes' => 'example.read', 'write' => false, 'title' => 'example_ping', 'params' => []], $tools['example_ping']);
		$this->assertTrue(ViewTools::isEntries($tools));
		// A tool marked for two views is callable from each.
		$this->assertArrayHasKey('example_both', ViewTools::fromListing([self::tool('example_both', self::markedMeta(['example.read'], ['ui://example/other.html', self::EXAMPLE_URI]))], 'ui://example/other.html'));
	}

	public function testLeavesOutAMarkedToolTheViewMayNotCall(): void {
		$tools = ViewTools::fromListing([
			self::tool('other_view', self::markedMeta(['example.read'], ['ui://example/other.html'])),
			self::tool('no_scopes', [ViewTools::VIEWS_META_KEY => [self::EXAMPLE_URI]]),
			self::tool('bad_scope', self::markedMeta(['example.read openid'])),
			self::tool('model_only', self::markedMeta(['example.read'], [self::EXAMPLE_URI], ['model'])),
			self::tool('ui_not_a_map', [...self::markedMeta(['example.read']), 'ui' => 'app']),
		], self::EXAMPLE_URI);

		$this->assertSame([], $tools);
	}

	/** A marker that is not well formed is ignored as a whole (fail closed). */
	public function testAMalformedMarkerNamesNoView(): void {
		$tooMany = array_map(static fn (int $i): string => "ui://example/v$i.html", range(1, 16));
		$malformed = [
			self::EXAMPLE_URI, [], null, 7, ['uri' => self::EXAMPLE_URI],
			[...$tooMany, self::EXAMPLE_URI],
			[self::EXAMPLE_URI, 'https://example.test/home.html'],
			[self::EXAMPLE_URI, 7],
			[self::EXAMPLE_URI, self::EXAMPLE_URI],
			[self::EXAMPLE_URI, 'ui://example/a b.html'],
			[self::EXAMPLE_URI, 'ui://example/<x>.html'],
			[self::EXAMPLE_URI, 'ui://' . str_repeat('a', 600)],
		];
		foreach ($malformed as $views) {
			$this->assertSame([], ViewTools::views([ViewTools::VIEWS_META_KEY => $views]), json_encode($views));
			$this->assertSame([], ViewTools::fromListing([self::tool('t', self::markedMeta(['example.read'], $views))], self::EXAMPLE_URI), json_encode($views));
		}
		$this->assertSame([], ViewTools::views(null));
		// Sixteen distinct views is the most a marker may name.
		$this->assertSame($tooMany, ViewTools::views([ViewTools::VIEWS_META_KEY => $tooMany]));
	}

	/**
	 * Whatever the server publishes as a marker, the views read from it are
	 * either all of its entries, each a view URI, or none.
	 */
	public function testAMarkerIsReadAllOrNothing(): void {
		$alphabet = ['a', '/', '.', ' ', "\n", '"', '<', 'ui://', 'ui://example/home.html'];
		$view = Generators::frequency(
			[4, Generators::elements(self::EXAMPLE_URI, 'ui://example/other.html', 'ui://plugin/view.html')],
			[1, PropertyGenerators::text($alphabet)],
			[1, Generators::map(static fn (string $s): string => self::EXAMPLE_URI . $s, PropertyGenerators::text($alphabet))],
		);
		$this->forAll(Generators::seq($view))->withMaxSize(6)
			->then(function (array $published): void {
				$wellFormed = static fn (string $v): bool => str_starts_with($v, 'ui://') && strlen($v) <= 512 && preg_match('/[ \x00-\x1f"<>]/', $v) !== 1;
				$expected = $published !== [] && count(array_unique($published)) === count($published)
					&& count(array_filter($published, $wellFormed)) === count($published) ? $published : [];
				$this->assertSame($expected, ViewTools::views([ViewTools::VIEWS_META_KEY => $published]));
			});
	}

	public function testAMarkedToolWritesUnlessReadOnlyOrRecord(): void {
		$tools = ViewTools::fromListing([
			self::tool('read', self::markedMeta(['example.read'])),
			self::tool('change', [...self::markedMeta(['example.write']), ViewTools::EFFECT_META_KEY => 'copy'], false),
			self::tool('record', [...self::markedMeta(['example.write']), ViewTools::EFFECT_META_KEY => 'record'], false),
			self::tool('in_place', [...self::markedMeta(['example.write']), ViewTools::EFFECT_META_KEY => 'in_place'], null),
		], self::EXAMPLE_URI);

		$this->assertSame(['read' => false, 'change' => true, 'record' => false, 'in_place' => true], array_map(static fn (array $tool): bool => $tool['write'], $tools));
	}

	/** The marker grants the call only: never the view's launch. */
	public function testAMarkedToolIsNeverTheViewsLaunchTool(): void {
		$tools = ViewTools::fromListing([
			self::tool('example_ping', [...self::markedMeta(['example.read']), ViewTools::LAUNCH_META_KEY => self::NAV_LAUNCH]),
			self::tool('example_home', [...self::viewerMeta(['example.read'], null, self::EXAMPLE_URI), ViewTools::LAUNCH_META_KEY => self::NAV_LAUNCH]),
		], self::EXAMPLE_URI);

		$this->assertArrayNotHasKey('launch', $tools['example_ping']);
		$this->assertSame('example_home', ViewTools::launchTool($tools, self::EXAMPLE_URI));
		// Alone, a marked tool publishing a launch leaves the view with none.
		unset($tools['example_home']);
		$this->assertNull(ViewTools::launchTool($tools, self::EXAMPLE_URI));
		// A built-in view's launch tool must be bound to it.
		$this->assertSame([], ViewTools::fromListing([self::tool('open_document', self::markedMeta(['files.read'], [ViewTools::DOCUMENT_VIEWER_URI]))], ViewTools::DOCUMENT_VIEWER_URI));
	}

	public function testTheLaunchToolsScopesIncludeTheMarkedTools(): void {
		$tools = ViewTools::fromListing([
			self::tool('example_home', [...self::viewerMeta(['example.read'], null, self::EXAMPLE_URI), ViewTools::LAUNCH_META_KEY => self::NAV_LAUNCH]),
			self::tool('example_save', [...self::markedMeta(['example.write']), ViewTools::EFFECT_META_KEY => 'copy'], false),
		], self::EXAMPLE_URI);

		$this->assertSame('example.read example.write', ViewTools::scopesFor($tools, self::EXAMPLE_URI, 'example_home'));
		$this->assertSame('example.write', ViewTools::scopesFor($tools, self::EXAMPLE_URI, 'example_save'));
	}

	public function testLaunchEntriesNeverOfferAMarkedTool(): void {
		$scoped = [ViewTools::SCOPES_META_KEY => ['example.read']];
		$client = $this->createMock(Client::class);
		$client->method('listResources')->willReturn(new ListResourcesResult([new ResourceDefinition(self::EXAMPLE_URI, 'example', meta: $scoped)]));
		$client->method('readResource')->willReturn(new ReadResourceResult([new TextResourceContents(self::EXAMPLE_URI, 'text/html;profile=mcp-app', '<p>', $scoped)]));
		$client->method('listTools')->willReturn(new ListToolsResult([
			self::tool('example_ping', [...self::markedMeta(['example.read']), ViewTools::LAUNCH_META_KEY => self::NAV_LAUNCH]),
		]));
		$factory = $this->createMock(McpClientFactory::class);
		$factory->method('connect')->willReturn($client);

		$this->assertSame([], (new ViewTools($factory, $this->arrayCacheFactory(), $this->createMock(LoggerInterface::class)))->launchEntries('alice'));
	}

	/** A server from before the marker publishes bound tools only: the entries are as they were. */
	public function testAnOlderServersListingGivesTheSameEntries(): void {
		$tools = ViewTools::fromListing([
			self::tool('sar_open_redaction', [...self::viewerMeta(['files.read'], null, self::SAR_URI), ViewTools::LAUNCH_META_KEY => self::LAUNCH]),
			self::tool('sar_apply_changes', [...self::viewerMeta(['files.read', 'files.write'], ['app'], self::SAR_URI), ViewTools::EFFECT_META_KEY => 'copy'], null, 'Save'),
			self::tool('sar_note', [...self::viewerMeta(['files.read'], ['app'], self::SAR_URI), ViewTools::EFFECT_META_KEY => 'record'], false),
			self::tool('other_view', self::viewerMeta(['files.read'], ['app'], 'ui://other/view.html')),
			self::tool('model_tool', [ViewTools::SCOPES_META_KEY => ['files.read']]),
		], self::SAR_URI);

		$this->assertSame([
			'sar_open_redaction' => ['scopes' => 'files.read', 'write' => false, 'title' => 'sar_open_redaction', 'params' => [],
				'launch' => ['placement' => 'file_action', 'label' => 'Redact', 'icon' => 'shield-lock-outline', 'mime_types' => ['application/pdf']]],
			'sar_apply_changes' => ['scopes' => 'files.read files.write', 'write' => true, 'title' => 'Save', 'params' => []],
			'sar_note' => ['scopes' => 'files.read', 'write' => false, 'title' => 'sar_note', 'params' => []],
		], $tools);
	}

	/**
	 * A listing cached before the marker (v7) or the person flag (v8) was read
	 * would hide them until it expired.
	 */
	public function testTheCacheNamespaceMovedWithTheMarker(): void {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->expects($this->once())->method('createDistributed')->with('astrolabe-mcp-app-tools-v8')->willReturn($this->createMock(ICache::class));

		$this->assertInstanceOf(ViewTools::class, new ViewTools($this->createMock(McpClientFactory::class), $factory, $this->createMock(LoggerInterface::class)));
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

	/** A cached entry whose person flag is not a bool is looked up again. */
	public function testACachedEntryWithAMalformedPersonFlagIsStale(): void {
		$entry = ['scopes' => 'example.write', 'write' => true, 'title' => 'x', 'params' => []];
		$this->assertTrue(ViewTools::isEntries(['t' => $entry + ['person' => true]]));
		$this->assertFalse(ViewTools::isEntries(['t' => $entry + ['person' => 'true']]));
	}
}
