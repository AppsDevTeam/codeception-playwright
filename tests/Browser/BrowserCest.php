<?php

declare(strict_types=1);

namespace Tests\Browser;

use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\BrowserTester;

class BrowserCest
{
	public function seePage(BrowserTester $I): void
	{
		$I->amOnPage('/');
		$I->see('Ahoj z testovací stránky');
		$I->seeInTitle('Testovací stránka');
		$I->seeHeadLinksLoad();
	}

	public function consoleErrorFailsStep(BrowserTester $I): void
	{
		$error = $this->catchFailure(static fn() => $I->amOnPage('/console-error.php'));
		$I->assertStringContainsString('testovaci chyba v konzoli', $error);
		$I->see('Stránka s chybou v konzoli');
	}

	public function uncaughtExceptionFailsStep(BrowserTester $I): void
	{
		$error = $this->catchFailure(static fn() => $I->amOnPage('/page-error.php?load'));
		$I->assertStringContainsString('Error: testovaci vyjimka pri nacteni', $error);
		$I->assertStringContainsString('page-error.php', $error);

		$I->amOnPage('/page-error.php');
		$error = $this->catchFailure(static fn() => $I->click('#throw'));
		$I->assertStringContainsString('TypeError: testovaci vyjimka po kliknuti', $error);
		$error = $this->catchFailure(static fn() => $I->click('#reject'));
		$I->assertStringContainsString('Error: testovaci odmitnuty promise', $error);
		// každá chyba se hlásí jen jednou
		$I->see('Stránka s výjimkou ve skriptu');
	}

	public function expectedExceptionDoesNotFail(BrowserTester $I): void
	{
		$I->amOnPage('/page-error.php');
		$I->expectConsoleError('~testovaci vyjimka po kliknuti~');
		$I->click('#throw');
		$I->see('Stránka s výjimkou ve skriptu');
	}

	public function missingHeadLinkFails(BrowserTester $I): void
	{
		$I->amOnPage('/broken-head.php');
		$error = $this->catchFailure(static fn() => $I->seeHeadLinksLoad());
		$I->assertStringContainsString('404 manifest', $error);
	}

	public function failedActionFailsAsAssertion(BrowserTester $I): void
	{
		$I->amOnPage('/');
		$error = $this->catchFailure(static fn() => $I->see('Text, který na stránce není'));
		$I->assertStringContainsString('Text, který na stránce není', $error);
	}

	public function expectedConsoleErrorDoesNotFail(BrowserTester $I): void
	{
		$I->expectConsoleError('~testovaci chyba v konzoli~');
		$I->amOnPage('/console-error.php');
		$I->expectConsoleError('~status of 403~');
		$I->amOnPage('/forbidden.php');
		$I->see('Přístup odepřen');
	}

	public function waitForJSUnderCspWithoutUnsafeEval(BrowserTester $I): void
	{
		$I->amOnPage('/csp.php');
		$I->waitForJS('window.ready === true', 3);
	}

	private function catchFailure(callable $step): string
	{
		try {
			$step();
		} catch (AssertionFailedError $e) {
			return $e->getMessage();
		}
		throw new AssertionFailedError('Krok měl selhat');
	}
}
