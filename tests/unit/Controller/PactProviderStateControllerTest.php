<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Controller;

use OCA\Astrolabe\Controller\PactProviderStateController;
use OCA\Astrolabe\Db\ApprovalConfirmationMapper;
use OCA\Astrolabe\Service\BackgroundSyncCredentialStorage;
use OCA\Astrolabe\Service\SearchSources;
use OCA\Astrolabe\Tests\Unit\Db\InMemoryApprovalConfirmationMapper;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PactProviderStateControllerTest extends TestCase {
	private IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private BackgroundSyncCredentialStorage&MockObject $credentialStorage;
	private InMemoryApprovalConfirmationMapper $confirmations;
	private PactProviderStateController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->credentialStorage = $this->createMock(BackgroundSyncCredentialStorage::class);
		$this->confirmations = new InMemoryApprovalConfirmationMapper($this->createMock(IDBConnection::class));
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);
		$this->controller = new PactProviderStateController(
			'astrolabe',
			$this->createMock(IRequest::class),
			$this->config,
			$this->appConfig,
			$this->credentialStorage,
			$this->confirmations,
			$time,
		);
	}

	private function enable(bool $enabled = true): void {
		$this->config->method('getSystemValueBool')
			->with(PactProviderStateController::SYSTEM_FLAG, false)
			->willReturn($enabled);
	}

	public function testIsNotFoundWithoutTheSystemFlag(): void {
		$this->enable(false);
		$this->credentialStorage->expects($this->never())->method($this->anything());
		$this->appConfig->expects($this->never())->method($this->anything());

		$response = $this->controller->handle('user alice has provisioned background-sync credentials');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testRejectsAnUnknownState(): void {
		$this->enable();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->handle('no such state')->getStatus());
	}

	public function testRejectsAnUnknownActionWithoutTouchingState(): void {
		$this->enable();
		$this->credentialStorage->expects($this->never())->method($this->anything());

		$response = $this->controller->handle('user alice has provisioned background-sync credentials', 'tear-down');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testProvisionsAliceAndRemovesHerOnTeardown(): void {
		$this->enable();
		$state = 'user alice has provisioned background-sync credentials';
		$this->credentialStorage->expects($this->once())->method('storeAppPassword')
			->with('alice', $this->callback(fn (string $p): bool => strlen($p) >= 20));
		$this->credentialStorage->expects($this->once())->method('deleteAppPassword')->with('alice');

		$this->assertSame(Http::STATUS_OK, $this->controller->handle($state, 'setup')->getStatus());
		$this->assertSame(Http::STATUS_OK, $this->controller->handle($state, 'teardown')->getStatus());
	}

	public function testEnsuresBobHasNoCredentials(): void {
		$this->enable();
		$state = 'user bob has no background-sync credentials';
		$this->credentialStorage->expects($this->once())->method('deleteAppPassword')->with('bob');

		$this->controller->handle($state, 'setup');
		$this->controller->handle($state, 'teardown');
	}

	/** @return array<string, array{string}> */
	public static function actions(): array {
		return ['setup' => ['setup'], 'teardown' => ['teardown']];
	}

	#[DataProvider('actions')]
	public function testApprovedSourcesClearTheAdminDisabledSet(string $action): void {
		$this->enable();
		$this->appConfig->expects($this->once())->method('deleteKey')->with('astrolabe', 'disabled_search_sources');
		$this->config->expects($this->once())->method('deleteUserValue')
			->with('admin', 'astrolabe', 'user_disabled_search_sources');

		$this->controller->handle('astrolabe has approved file and note for semantic search', $action);
	}

	public function testDisablesEverySourceAndResetsOnTeardown(): void {
		$this->enable();
		$state = 'astrolabe has disabled all sources for semantic search';
		$this->appConfig->expects($this->once())->method('setValueString')
			->with('astrolabe', 'disabled_search_sources', '["notes","files","deck","news","mail","calendar","contacts","collectives"]');
		$this->appConfig->expects($this->once())->method('deleteKey')->with('astrolabe', 'disabled_search_sources');

		$this->controller->handle($state, 'setup');
		$this->controller->handle($state, 'teardown');
	}

	public function testNarrowsTheVerifierToFilesAndResetsOnTeardown(): void {
		$this->enable();
		$state = 'astrolabe reports effective sources for a user who disabled notes';
		$this->config->expects($this->once())->method('setUserValue')
			->with('admin', 'astrolabe', 'user_disabled_search_sources', '["notes","deck","news","mail","calendar","contacts","collectives"]');
		$this->config->expects($this->once())->method('deleteUserValue')
			->with('admin', 'astrolabe', 'user_disabled_search_sources');

		$this->controller->handle($state, 'setup');
		$this->controller->handle($state, 'teardown');
	}

	public function testTheNarrowedVerifierSeesExactlyTheFileDocType(): void {
		$this->enable();
		$written = '';
		$this->config->method('setUserValue')
			->willReturnCallback(function (string $u, string $a, string $k, string $value) use (&$written): void {
				$written = $value;
			});
		$this->controller->handle('astrolabe reports effective sources for a user who disabled notes');

		// Read it back the way the capability does, with every source installed.
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn($written);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('[]');
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn(PactProviderStateController::VERIFIER_USER);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$sources = new SearchSources($appManager, $appConfig, $config, $session);

		$this->assertSame(['file'], $sources->effectiveEnabledDocTypes());
	}

	public function testTheConfirmationStateSeedsWhatThePactNamesAndTeardownRemovesIt(): void {
		$this->enable();
		$params = ['user_id' => 'carol', 'tool' => 'example_tool', 'token_hash' => hash('sha256', 'invented')];

		$this->controller->handle('a confirmation exists for user, tool and hash', 'setup', $params);
		$this->assertCount(1, $this->confirmations->rows);
		$row = array_values($this->confirmations->rows)[0];
		$this->assertSame(['carol', 'example_tool', hash('sha256', 'invented')], [$row->getUserId(), $row->getTool(), $row->getTokenHash()]);

		$this->controller->handle('a confirmation exists for user, tool and hash', 'teardown', $params);
		$this->assertSame([], $this->confirmations->rows);
	}

	public function testTheConfirmationStateHasDefaultsAndANoConfirmationStateClearsThem(): void {
		$this->enable();

		$this->controller->handle('a confirmation exists for user, tool and hash');
		$row = array_values($this->confirmations->rows)[0];
		$this->assertSame(PactProviderStateController::CONFIRMATION_USER, $row->getUserId());
		$this->assertSame(hash('sha256', PactProviderStateController::CONFIRMATION_TOKEN), $row->getTokenHash());

		$this->assertSame(Http::STATUS_OK, $this->controller->handle('no confirmation')->getStatus());
		$this->assertSame([], $this->confirmations->rows);
	}

	public function testTheConfirmationParamsHashAPlainToken(): void {
		[, , $hash] = PactProviderStateController::confirmationParams(['token' => 'abc']);
		$this->assertSame(hash('sha256', 'abc'), $hash);
		$this->assertTrue(ApprovalConfirmationMapper::isTokenHash($hash));
	}
}
