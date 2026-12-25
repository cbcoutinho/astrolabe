<?php

declare(strict_types=1);

/**
 * A standalone MCP server for tests and previews: three invented tools over notes.
 *
 * Run it from the repository root with PHP's built-in server:
 *
 *     ASTROLABE_FAKE_MCP_STATE_DIR=/some/writable/dir \
 *         php -S 127.0.0.1:8002 tests/fake-mcp-server/server.php
 *
 * - `GET /health` answers 200 once the server can serve `/mcp`.
 * - `/mcp` is MCP Streamable HTTP: the 2026-07-28 envelope, and the 2025-11-25
 *   `initialize` handshake the SDK serves beside it.
 * - Any other path answers 404.
 *
 * Environment:
 * - `ASTROLABE_FAKE_MCP_STATE_DIR` (required): a writable directory. The notes
 *   and the handshake-era sessions live there, so they survive a restart.
 *   Without it every request answers 500 and nothing is written.
 * - `ASTROLABE_FAKE_MCP_AUTOLOAD` (optional): one more Composer autoloader,
 *   loaded after this repository's. A `--no-dev` vendor tree has no PSR-7 or
 *   PSR-17 implementation, so point this at one that does.
 *
 * Tools:
 * - `example_list_notes` (read-only) lists the notes with their `archived` flag.
 *   Note 42 exists and is not archived in a fresh state directory.
 * - `example_archive_note` asks one form question with a single boolean field
 *   and archives the note only on an accepted answer whose field is true. Each
 *   change writes one line to stderr naming the note id.
 * - `example_archive_note_confirmed` is a person-confirmed write
 *   (`_meta` `nextcloud-mcp/effect: in_place`, `nextcloud-mcp/person: true`,
 *   nextcloud-mcp-server ADR-047): it takes `note_id` and a non-empty
 *   `approval` and archives the note without a question, since the person
 *   confirms in the host dialog. It does not check the approval.
 *
 * It accepts any `Authorization` header, or none, and checks no scope. It is a
 * test fixture: nothing under `tests/` is packaged with the app.
 *
 * With the 2025-11-25 handshake the question is answered in a second request
 * while the first one waits, so start the server with `PHP_CLI_SERVER_WORKERS=2`
 * or more for that era. The 2026-07-28 era re-sends the call with the answer and
 * needs one worker only.
 */

use Http\Discovery\Psr17Factory;
use Mcp\Schema\Elicitation\BooleanSchemaDefinition;
use Mcp\Schema\Elicitation\ElicitationSchema;
use Mcp\Schema\ServerCapabilities;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\RequestContext;
use Mcp\Server\Server;
use Mcp\Server\Session\FileSessionStore;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseInterface;

/** Answer with a plain-text body and stop. */
$plain = static function (int $status, string $text): never {
	http_response_code($status);
	header('Content-Type: text/plain; charset=utf-8');
	echo $text . "\n";
	exit;
};

$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($path) ? rtrim($path, '/') : '';

$stateDir = getenv('ASTROLABE_FAKE_MCP_STATE_DIR');
if (!is_string($stateDir) || trim($stateDir) === '') {
	$plain(500, 'ASTROLABE_FAKE_MCP_STATE_DIR is not set; the fake MCP server keeps its state there.');
}
$stateDir = rtrim($stateDir, '/');
if (!is_dir($stateDir) || !is_writable($stateDir)) {
	$plain(500, 'ASTROLABE_FAKE_MCP_STATE_DIR is not a writable directory.');
}

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
$extraAutoload = getenv('ASTROLABE_FAKE_MCP_AUTOLOAD');
if (is_string($extraAutoload) && $extraAutoload !== '') {
	require_once $extraAutoload;
}

if ($path !== '/health' && $path !== '/mcp') {
	$plain(404, 'Not found.');
}

try {
	$requestFactory = new Psr17Factory();
	$request = $requestFactory->createServerRequestFromGlobals();
} catch (\Throwable $e) {
	$plain(500, 'No PSR-7/PSR-17 implementation is loadable; set ASTROLABE_FAKE_MCP_AUTOLOAD. ' . $e->getMessage());
}

if ($path === '/health') {
	$plain(200, 'ok');
}

$stateFile = $stateDir . '/notes.json';

/**
 * The invented notes a fresh state directory starts with.
 *
 * @return array<int, array{id: int, title: string, archived: bool}>
 */
$seed = static fn (): array => [
	7 => ['id' => 7, 'title' => 'Example shopping list', 'archived' => false],
	42 => ['id' => 42, 'title' => 'Example meeting notes', 'archived' => false],
	99 => ['id' => 99, 'title' => 'Example old draft', 'archived' => true],
];

/** @return array<int, array{id: int, title: string, archived: bool}> */
$load = static function () use ($stateFile, $seed): array {
	$raw = is_file($stateFile) ? file_get_contents($stateFile) : false;
	if (!is_string($raw)) {
		return $seed();
	}
	$decoded = json_decode($raw, true);
	if (!is_array($decoded)) {
		return $seed();
	}
	$notes = [];
	foreach ($decoded as $note) {
		if (is_array($note) && is_int($note['id'] ?? null)) {
			$notes[$note['id']] = [
				'id' => $note['id'],
				'title' => (string)($note['title'] ?? ''),
				'archived' => (bool)($note['archived'] ?? false),
			];
		}
	}
	return $notes;
};

/**
 * Written to a temporary file and renamed over the old one, so a reader never
 * sees half a file and a killed server never leaves one.
 *
 * @param array<int, array{id: int, title: string, archived: bool}> $notes
 */
$save = static function (array $notes) use ($stateDir, $stateFile): void {
	$tmp = tempnam($stateDir, 'notes.');
	if ($tmp === false
		|| file_put_contents($tmp, json_encode(array_values($notes), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) === false
		|| !rename($tmp, $stateFile)) {
		throw new \RuntimeException('Could not write the fake MCP server state.');
	}
};

/** Runs `$fn` under an exclusive lock, so two workers cannot lose each other's change. */
$locked = static function (callable $fn) use ($stateDir): mixed {
	$lock = fopen($stateDir . '/notes.lock', 'c');
	if ($lock === false) {
		throw new \RuntimeException('Could not open the fake MCP server lock file.');
	}
	try {
		flock($lock, LOCK_EX);
		return $fn();
	} finally {
		flock($lock, LOCK_UN);
		fclose($lock);
	}
};

$listNotes = static fn (): string => json_encode(
	['notes' => array_values($load())],
	JSON_THROW_ON_ERROR,
);

$archiveNote = static function (RequestContext $context, int $note_id) use ($load, $save, $locked): string {
	// Checked before asking: there is nothing to confirm for a note that does
	// not exist. Everything above the question may run more than once, since
	// the 2026-07-28 era re-sends the whole call with the answer.
	if (!isset($load()[$note_id])) {
		return sprintf('There is no note %d. Nothing was changed.', $note_id);
	}

	$answer = $context->getClientGateway()->elicit(
		sprintf('Archive note %d?', $note_id),
		new ElicitationSchema(
			['confirm' => new BooleanSchemaDefinition('Archive', 'Archive this note', false)],
			['confirm'],
		),
		key: 'confirm',
	);
	if (!$answer->isAccepted() || ($answer->content['confirm'] ?? false) !== true) {
		return sprintf('Note %d was not archived. Nothing was changed.', $note_id);
	}

	return $locked(static function () use ($note_id, $load, $save): string {
		$notes = $load();
		if (!isset($notes[$note_id])) {
			return sprintf('There is no note %d. Nothing was changed.', $note_id);
		}
		if ($notes[$note_id]['archived']) {
			return sprintf('Note %d is already archived. Nothing was changed.', $note_id);
		}
		$notes[$note_id]['archived'] = true;
		$save($notes);
		// STDERR is defined only in the CLI SAPI, not under `php -S`.
		file_put_contents('php://stderr', sprintf("fake-mcp: archived note %d\n", $note_id));
		return sprintf('Note %d was archived.', $note_id);
	});
};

/**
 * The person-confirmed tool (nextcloud-mcp-server ADR-047): archives a note
 * with no question asked, because the person confirmed in the host dialog.
 * It checks only that an `approval` was sent; this fixture does not verify
 * it or consume a confirmation, as the real MCP server does.
 */
$archiveNoteConfirmed = static function (int $note_id, string $approval) use ($load, $save, $locked): string {
	if ($approval === '') {
		return 'An approval is required. Nothing was changed.';
	}
	return $locked(static function () use ($note_id, $load, $save): string {
		$notes = $load();
		if (!isset($notes[$note_id])) {
			return sprintf('There is no note %d. Nothing was changed.', $note_id);
		}
		if ($notes[$note_id]['archived']) {
			return sprintf('Note %d is already archived. Nothing was changed.', $note_id);
		}
		$notes[$note_id]['archived'] = true;
		$save($notes);
		file_put_contents('php://stderr', sprintf("fake-mcp: archived note %d after a person's confirmation\n", $note_id));
		return sprintf('Note %d was archived.', $note_id);
	});
};

$server = Server::builder()
	->setServerInfo('Astrolabe fake MCP server', '1.0.0')
	->setCapabilities(new ServerCapabilities(tools: true))
	// The handshake era answers a question in a second request, which has to
	// find the waiting one: that needs a session that outlives the request.
	->setSession(new FileSessionStore($stateDir . '/sessions'))
	->addTool(
		$listNotes,
		name: 'example_list_notes',
		title: 'List notes',
		description: 'Lists the example notes, each with its id, title and archived flag.',
		annotations: new ToolAnnotations(readOnlyHint: true),
		inputSchema: ['type' => 'object', 'properties' => []],
	)
	->addTool(
		$archiveNote,
		name: 'example_archive_note',
		title: 'Archive note',
		description: 'Archives one example note by id, after asking for confirmation.',
		annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true),
		inputSchema: [
			'type' => 'object',
			'properties' => ['note_id' => ['type' => 'integer', 'description' => 'The id of the note to archive']],
			'required' => ['note_id'],
		],
		meta: ['nextcloud-mcp/effect' => 'in_place'],
	)
	->addTool(
		$archiveNoteConfirmed,
		name: 'example_archive_note_confirmed',
		title: 'Archive note (person-confirmed)',
		description: 'Archives one example note by id once a person confirmed it in the host page.',
		annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true),
		inputSchema: [
			'type' => 'object',
			'properties' => [
				'note_id' => ['type' => 'integer', 'description' => 'The id of the note to archive'],
				'approval' => ['type' => 'string', 'description' => 'The approval token its prepare step minted'],
			],
			'required' => ['note_id', 'approval'],
		],
		meta: ['nextcloud-mcp/effect' => 'in_place', 'nextcloud-mcp/person' => true],
	)
	->build();

$response = $server->run(new StreamableHttpTransport($request));
if (!$response instanceof ResponseInterface) {
	$plain(500, 'The MCP transport returned no HTTP response.');
}

// Emitted by hand: the SDK examples use Laminas' SapiEmitter, which is not a
// dependency of this repository.
http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
	foreach ($values as $value) {
		header($name . ': ' . $value, false);
	}
}
$body = $response->getBody();
if ($body->isSeekable()) {
	$body->rewind();
}
while (!$body->eof()) {
	$chunk = $body->read(8192);
	if ($chunk === '') {
		break;
	}
	echo $chunk;
	flush();
}
