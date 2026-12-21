<?php

declare(strict_types=1);

namespace OCA\Astrolabe\Tests\Unit\Service\Assistant;

use Mcp\Schema\Elicitation\ElicitationSchema;
use Mcp\Schema\Enum\ElicitAction;
use Mcp\Schema\Enum\ElicitationMode;
use Mcp\Schema\Request\ElicitRequest;
use OCA\Astrolabe\Service\Assistant\ConfirmationGate;
use PHPUnit\Framework\TestCase;

/**
 * The callback that answers the MCP server's confirmation questions.
 *
 * Fixtures are the invented `example_archive_note` tool's questions.
 */
final class ConfirmationGateTest extends TestCase {
	public const MESSAGE = 'Archive the note "Holiday packing list" (id 42)? It moves to the Archive folder. Change ref 3f9a1c0b2d4e.';
	public const CHANGED_MESSAGE = 'Archive the note "Holiday packing list" (id 42)? It moves to the Archive folder. Change ref 7b21e9d04c55.';
	public const BOOLEAN_FORM = ['type' => 'object', 'properties' => ['confirm' => ['type' => 'boolean', 'default' => false]], 'required' => ['confirm']];
	public const EMPTY_FORM = ['type' => 'object', 'properties' => []];

	public static function request(string $message = self::MESSAGE, array $schema = self::BOOLEAN_FORM): ElicitRequest {
		return new ElicitRequest($message, ElicitationSchema::fromArray($schema));
	}

	/** The digest of a question as the gate computes it from a request. */
	public static function digestOf(string $message = self::MESSAGE, array $schema = self::BOOLEAN_FORM): string {
		return ConfirmationGate::digest($message, ElicitationSchema::fromArray($schema)->jsonSerialize());
	}

	public function testAFirstCallRecordsTheQuestionAndCancels(): void {
		$gate = new ConfirmationGate();
		$gate->begin(true);

		$answer = $gate(self::request());

		$this->assertSame(ElicitAction::Cancel, $answer->action);
		$this->assertNull($answer->content);
		$this->assertSame(self::MESSAGE, $gate->question()['message'] ?? null);
		$this->assertSame(self::digestOf(), $gate->question()['digest'] ?? null);
		$this->assertFalse($gate->refused());
	}

	public function testTheConfirmedQuestionIsAcceptedWithTheBooleanSetToTrue(): void {
		$gate = new ConfirmationGate();
		$gate->begin(true, self::digestOf());

		$answer = $gate(self::request());

		$this->assertSame(ElicitAction::Accept, $answer->action);
		$this->assertSame(['confirm' => true], $answer->content);
		$this->assertNull($gate->question(), 'an accepted question is not recorded as pending');
		$this->assertFalse($gate->refused());
	}

	/**
	 * The SDK's schema class cannot hold a form with no fields, so the decision
	 * is exercised on the plain request parts here.
	 */
	public function testAFormWithoutFieldsIsAskedThenAcceptedWithoutContent(): void {
		$gate = new ConfirmationGate();
		$gate->begin(true);
		$first = $gate->answer(ElicitationMode::Form, self::MESSAGE, self::EMPTY_FORM);
		$this->assertSame(ElicitAction::Cancel, $first->action);
		$digest = $gate->question()['digest'] ?? '';
		$this->assertSame(ConfirmationGate::digest(self::MESSAGE, self::EMPTY_FORM), $digest);

		$gate->begin(true, $digest);
		$second = $gate->answer(ElicitationMode::Form, self::MESSAGE, self::EMPTY_FORM);

		$this->assertSame(ElicitAction::Accept, $second->action);
		$this->assertNull($second->content, 'accepting the question is the yes');
	}

	public function testAChangedQuestionIsCancelledAndRecorded(): void {
		$gate = new ConfirmationGate();
		$gate->begin(true, self::digestOf());

		$answer = $gate(self::request(self::CHANGED_MESSAGE));

		$this->assertSame(ElicitAction::Cancel, $answer->action);
		$this->assertFalse($gate->refused());
		$this->assertSame(self::CHANGED_MESSAGE, $gate->question()['message'] ?? null);
		$this->assertNotSame(self::digestOf(), $gate->question()['digest'] ?? null);
	}

	public function testASecondQuestionInTheSameCallIsCancelled(): void {
		$gate = new ConfirmationGate();
		$gate->begin(true, self::digestOf());

		$this->assertSame(ElicitAction::Accept, $gate(self::request())->action);
		$this->assertSame(ElicitAction::Cancel, $gate(self::request())->action, 'one question per call');
	}

	public function testAFormWithAStringFieldIsDeclined(): void {
		$gate = new ConfirmationGate();
		$gate->begin(true);

		$answer = $gate(self::request(self::MESSAGE, ['type' => 'object', 'properties' => ['reason' => ['type' => 'string']]]));

		$this->assertSame(ElicitAction::Decline, $answer->action);
		$this->assertTrue($gate->refused());
		$this->assertNull($gate->question(), 'nothing to store');
	}

	public function testAUrlModeRequestIsDeclined(): void {
		$gate = new ConfirmationGate();
		$gate->begin(true);

		$answer = $gate(new ElicitRequest(self::MESSAGE, null, ElicitationMode::Url, 'https://example.test/approve'));

		$this->assertSame(ElicitAction::Decline, $answer->action);
		$this->assertTrue($gate->refused());
		$this->assertNull($gate->question());
	}

	public function testAQuestionFromAToolThatIsNotAConfirmableWriteIsDeclined(): void {
		$gate = new ConfirmationGate();
		$gate->begin(false);

		$answer = $gate(self::request());

		$this->assertSame(ElicitAction::Decline, $answer->action);
		$this->assertTrue($gate->refused());
	}

	/** Without a stored digest there is nothing the gate may accept. */
	public function testNothingIsAcceptedOnAFirstCall(): void {
		$gate = new ConfirmationGate();
		foreach ([self::BOOLEAN_FORM, self::EMPTY_FORM] as $schema) {
			$gate->begin(true);
			$this->assertNotSame(ElicitAction::Accept, $gate->answer(ElicitationMode::Form, self::MESSAGE, $schema)->action);
		}
	}

	public function testBeginForgetsTheLastCall(): void {
		$gate = new ConfirmationGate();
		$gate->begin(false);
		$gate(self::request());
		$gate->begin(true);

		$this->assertFalse($gate->refused());
		$this->assertNull($gate->question());
	}

	public function testTheDigestIgnoresKeyOrderButNotContent(): void {
		$reordered = ['required' => ['confirm'], 'properties' => ['confirm' => ['default' => false, 'type' => 'boolean']], 'type' => 'object'];
		$this->assertSame(
			ConfirmationGate::digest(self::MESSAGE, self::BOOLEAN_FORM),
			ConfirmationGate::digest(self::MESSAGE, $reordered),
		);
		$this->assertNotSame(
			ConfirmationGate::digest(self::MESSAGE, self::BOOLEAN_FORM),
			ConfirmationGate::digest(self::CHANGED_MESSAGE, self::BOOLEAN_FORM),
		);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', ConfirmationGate::digest(self::MESSAGE, self::BOOLEAN_FORM));
	}

	public function testOnlyASingleBooleanOrNoFieldCountsAsAYesNoForm(): void {
		$this->assertSame('confirm', ConfirmationGate::confirmField(self::BOOLEAN_FORM));
		$this->assertNull(ConfirmationGate::confirmField(self::EMPTY_FORM));
		$this->assertFalse(ConfirmationGate::confirmField(['type' => 'object', 'properties' => ['reason' => ['type' => 'string']]]));
		$this->assertFalse(ConfirmationGate::confirmField(['type' => 'object', 'properties' => [
			'confirm' => ['type' => 'boolean'],
			'also' => ['type' => 'boolean'],
		]]));
		$this->assertFalse(ConfirmationGate::confirmField(['type' => 'array', 'properties' => []]));
	}
}
