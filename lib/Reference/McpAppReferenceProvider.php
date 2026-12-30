<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Reference;

use OCA\Astrolabe\Service\McpApp\RedactionProposals;
use OCA\Astrolabe\Service\McpApp\ViewTools;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * Claims this instance's Astrolabe page links (…/apps/astrolabe/?…, with or
 * without index.php) for Nextcloud's link previews.
 *
 * An "open in MCP App" link (?app_file_id=N[&chunk_index=M]) becomes a rich
 * object the astrolabe_mcp_app widget mounts the document viewer for
 * (exploratory POC). Only ids travel: the viewer's own open_document call
 * does the access check with the viewing user's token.
 *
 * Every other Astrolabe page link — the doc_type/doc_id citation links of the
 * Assistant's Sources list and of Unified Search, or a link with missing or
 * malformed parts — is matched too and resolves to null, so Nextcloud shows
 * no preview box for it. Left unmatched, core would fall back to its OpenGraph
 * provider, which fetches the page without the user's session and shows the
 * raw address as the box's title.
 */
final class McpAppReferenceProvider implements IReferenceProvider {
	public const RICH_OBJECT_TYPE = 'astrolabe_mcp_app';

	/** @psalm-suppress PossiblyUnusedMethod — constructed via DI. */
	public function __construct(
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
	) {
	}

	#[\Override]
	public function matchReference(string $referenceText): bool {
		return $this->isAstrolabePageLink($referenceText);
	}

	#[\Override]
	public function resolveReference(string $referenceText): ?IReference {
		$ids = $this->parse($referenceText);
		if ($ids === null) {
			// A citation link (or any other non-viewer Astrolabe link) resolves
			// to null on purpose: no box, and no OpenGraph fallback. A readable
			// box would need the document's title, but the link's own `title`
			// parameter can be written by anyone, and the reference cache is
			// shared by all users (one entry per URL), so a title looked up for
			// one user must not be served to the next. Real previews from the
			// owning app are left to Deck card #2837.
			return null;
		}
		$reference = new Reference($referenceText);
		$reference->setTitle($this->l10n->t('Document %d', [$ids['file_id']]));
		$reference->setRichObject(self::RICH_OBJECT_TYPE, $ids);
		return $reference;
	}

	/** Whether the text is a link to this instance's Astrolabe page, with a query. */
	private function isAstrolabePageLink(string $text): bool {
		$base = $this->urlGenerator->getAbsoluteURL('/');
		return str_starts_with($text, $base)
			&& preg_match('#^(?:index\.php/)?apps/astrolabe/?\?#', substr($text, strlen($base))) === 1;
	}

	/** @return array{file_id: int, chunk_index: ?int, proposal: ?string, view: ?string}|null */
	private function parse(string $text): ?array {
		if (!$this->isAstrolabePageLink($text)) {
			return null;
		}
		parse_str((string)parse_url($text, PHP_URL_QUERY), $q);
		$str = static fn (string $key): string => isset($q[$key]) && is_string($q[$key]) ? $q[$key] : '';
		$fileId = $str('app_file_id');
		$chunk = $str('chunk_index');
		$proposal = $str('proposal');
		$view = $str('app_view');
		if (!ctype_digit($fileId)) {
			return null;
		}
		return [
			'file_id' => (int)$fileId,
			'chunk_index' => ctype_digit($chunk) ? (int)$chunk : null,
			// Opaque id only; McpAppController resolves it per viewing user.
			'proposal' => preg_match(RedactionProposals::ID_PATTERN, $proposal) === 1 ? $proposal : null,
			// The view to open, when not the document viewer; McpAppController
			// resolves its launch tool per viewing user.
			'view' => ViewTools::isViewUri($view) ? $view : null,
		];
	}

	// Per-URL cache entry; user-independent, since it carries ids only (and
	// a non-viewer link resolves to null, which core does not cache).
	#[\Override]
	public function getCachePrefix(string $referenceId): string {
		return $referenceId;
	}

	#[\Override]
	public function getCacheKey(string $referenceId): ?string {
		return null;
	}
}
