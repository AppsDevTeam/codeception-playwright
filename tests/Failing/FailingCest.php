<?php

declare(strict_types=1);

namespace Tests\Failing;

use Tests\Support\FailingTester;

class FailingCest
{
	public function failedStepKeepsItsError(FailingTester $I): void
	{
		$I->amOnPage('/');
		$I->see('Text, ktery na strance neni');
	}

	public function missingExpectedConsoleError(FailingTester $I): void
	{
		$I->expectConsoleError('~nikdy nenastane~');
		$I->amOnPage('/');
	}

	public function unexpectedConsoleErrorDespiteExpectation(FailingTester $I): void
	{
		$I->expectConsoleError('~status of 403~');
		$I->amOnPage('/console-error.php');
	}
}
