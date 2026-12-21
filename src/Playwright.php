<?php

declare(strict_types=1);

namespace ADT\Codeception;

use Codeception\Event\FailEvent;
use Codeception\Exception\ModuleException;
use Codeception\Module;
use Codeception\Step;
use Codeception\Test\Test;
use Codeception\TestInterface;
use Exception;
use PHPUnit\Framework\AssertionFailedError;

/**
 * Prohlížeč přes server Playwright (server.js balíčku, helper Playwright z codeceptjs). Akce modulu posílá serveru
 * po HTTP, prohlížeč běží v jeho kontejneru.
 *
 * Konfigurace: viz README.
 */
class Playwright extends Module
{
	/** Volby, které jsou jen pro tenhle modul - helper codeceptjs je nedostane. */
	private const MODULE_OPTIONS = ['pw_server', 'pw_debug', 'pw_timeout', 'failOnConsoleErrors', 'shardCookieUrls'];

	protected array $config = [
		'pw_server' => 'http://localhost:8191',
		'pw_debug' => false,
		'pw_timeout' => 600,
		'failOnConsoleErrors' => true,
		'shardCookieUrls' => [],
		'timeout' => 5000,
		'url' => '',
		'browser' => 'chromium',
		'show' => false,
	];

	protected ?string $testId = null;

	protected bool $testHasFailed = false;

	/** @var array<string, mixed>|null test, jak ho vrátil server (artefakty) */
	protected ?array $currentTest = null;

	/** @var list<string> regexy chyb konzole, které test čeká a ještě nenastaly */
	private array $expectedConsoleErrors = [];

	/** @var list<string> očekávání spotřebovaná v právě kontrolovaném kroku */
	private array $usedConsoleErrors = [];

	public function _initialize(): void
	{
		$shard = self::getShard();
		// Část suity puštěná souběžně jede přes vlastní server <host>_<i> - server drží jediný prohlížeč a souběžné
		// běhy by si ho přebíraly. Přes _setConfig: Codeception po každém testu vrací konfiguraci na zálohu.
		if ($shard !== null && !preg_match('~^\w+://[^:/]+_' . preg_quote($shard, '~') . '(?=[:/]|$)~', $this->config['pw_server'])) {
			$this->_setConfig(['pw_server' => preg_replace('~^(\w+://[^:/]+)~', '${1}_' . $shard, $this->config['pw_server'])]);
		}

		$this->sendCommand('', [
			...array_diff_key($this->config, array_flip(self::MODULE_OPTIONS)),
			'output_dir' => codecept_output_dir(),
			'data_dir' => codecept_data_dir(),
		], '/init');
	}

	public function _beforeSuite(array $settings = []): void
	{
		$this->sendCommand('beforeSuite', [], '/hook');
	}

	/**
	 * Server při dalším /init prohlížeč zavře sám, bez tohohle by ale do dalšího běhu chromium v kontejneru zůstalo.
	 */
	public function _afterSuite(): void
	{
		try {
			$this->sendCommand('afterSuite', [], '/hook');
			$this->_stopBrowser();
		} catch (\Throwable $e) {
			$this->debugSection('Playwright', $e->getMessage());
		}
	}

	public function _before(TestInterface $test): void
	{
		$this->testId = uniqid();
		$this->currentTest = null;
		$this->testHasFailed = false;
		$this->expectedConsoleErrors = [];
		$this->sendCommand('before', [
			'id' => $this->testId,
			'title' => $test->getMetadata()->getName(),
		], '/hook');
		$this->setShardCookie();
	}

	/**
	 * Očekávaná chyba konzole, která do konce testu nenastala, test shodí - jinak by test odepřeného přístupu prošel
	 * i tehdy, když stránka přístup nezamítne. Modul se o konci testu dozví až po vyhodnocení (výjimku z _after
	 * Codeception jen vypíše), selhání proto zapisuje rovnou do výsledků běhu.
	 */
	public function _after(TestInterface $test): void
	{
		$missing = $this->expectedConsoleErrors;
		$this->expectedConsoleErrors = [];
		if ($missing && $test instanceof Test) {
			$test->getResultAggregator()->addFailure(new FailEvent(
				$test,
				new AssertionFailedError('Očekávaná chyba v konzoli prohlížeče do konce testu nenastala: ' . implode(', ', $missing)),
				0.0,
			));
		}

		if ($this->testId === null) {
			return;
		}

		// Codeception nemá hook pro úspěšný test
		if (!$this->testHasFailed) {
			$this->sendCommand('passed', ['id' => $this->testId], '/hook');
		}
		$this->sendCommand('after', ['id' => $this->testId], '/hook');

		if ($this->currentTest) {
			$this->debugSection('Test', $this->currentTest);
			foreach ($this->currentTest['artifacts'] ?? [] as $artifact => $file) {
				$test->getMetadata()->addReport($artifact, $file);
			}
		}
		$this->currentTest = null;
		$this->testId = null;
	}

	/**
	 * Výjimka odsud by v Codeception zakryla původní chybu testu, proto se jen vypíše. Očekávanou chybu konzole test,
	 * který už spadl, často nedostal jen proto, že skončil dřív - druhé selhání by zakrylo to první (Codeception
	 * volá _failed před _after).
	 */
	public function _failed(TestInterface $test, Exception $fail): void
	{
		$this->testHasFailed = true;
		$this->expectedConsoleErrors = [];
		if ($this->testId === null) {
			return;
		}
		try {
			$this->sendCommand('failed', ['id' => $this->testId], '/hook');
		} catch (\Throwable $e) {
			$this->debugSection('Playwright', 'Hook failed: ' . $e->getMessage());
		}
	}

	/**
	 * Po kroku, který už selhal, by chyba konzole (často jen jeho důsledek) zakryla tu jeho - konzole se jen vyprázdní,
	 * aby ji nehlásil další krok.
	 */
	public function _afterStep(Step $step): void
	{
		if (!$this->config['failOnConsoleErrors'] || $step->getAction() === 'expectConsoleError') {
			return;
		}
		if ($step->hasFailed()) {
			$this->grabBrowserLogs();
			return;
		}
		$this->checkConsoleErrors();
	}

	public function _restart()
	{
		return $this->sendCommand('_restart');
	}

	public function _finishTest($test)
	{
		return $this->sendCommand('_finishTest', [$test]);
	}

	public function _getPageUrl()
	{
		return $this->sendCommand('_getPageUrl');
	}

	public function _startBrowser()
	{
		return $this->sendCommand('_startBrowser');
	}

	public function _stopBrowser()
	{
		return $this->sendCommand('_stopBrowser');
	}

	/**
	 * Chyby v konzoli prohlížeče od minulé kontroly (porušení CSP, zdroj s 404 nebo 500). Při
	 * failOnConsoleErrors se volá po každém kroku - PhpBrowser CSP nevyhodnocuje ani nenačítá zdroje stránky,
	 * zablokovaný skript nebo chybějící soubor by jinak prošel bez povšimnutí.
	 */
	public function dontSeeConsoleErrors(): void
	{
		$this->checkConsoleErrors();
	}

	/**
	 * Chyba konzole odpovídající regexu $pattern (text chyby s URL zdroje) test neshodí - stránka nebo požadavek,
	 * které test schválně posílá s odepřeným přístupem (403), na neexistující záznam (404) nebo neplatný (400).
	 * Platí od dalšího kroku do kroku, ve kterém chyba nastane (navigace po kliknutí ji může nahlásit až během
	 * čekání v dalším kroku), a do konce testu nastat musí. Jiná chyba krok shodí dál. Každé volání = jeden výskyt;
	 * opakovaný přístup na zakázanou stránku = volání před každým.
	 *
	 *     $I->expectConsoleError('~status of 403~');
	 *     $I->amOnPage('/admin/settings');
	 */
	public function expectConsoleError(string $pattern): void
	{
		if (@preg_match($pattern, '') === false) {
			throw new \InvalidArgumentException("expectConsoleError: '$pattern' není platný regulární výraz");
		}
		$this->expectedConsoleErrors[] = $pattern;
	}

	/**
	 * Manifest ani ikony headless prohlížeč nestahuje, jejich 404 by v konzoli nebyla.
	 */
	public function seeHeadLinksLoad(): void
	{
		$failed = $this->executeJS('(async () => {
			const failed = [];
			for (const link of document.querySelectorAll("head link[href]:not([rel=preconnect]):not([rel=dns-prefetch])")) {
				const response = await fetch(link.href, { credentials: "same-origin" });
				if (!response.ok) {
					failed.push(response.status + " " + link.rel + " " + link.href);
				}
			}
			return failed;
		})()');

		if ($failed) {
			throw new AssertionFailedError('Nenačtený zdroj z <head> na ' . $this->_getPageUrl() . ":\n" . implode("\n", $failed));
		}
	}

	public function amOnSubdomain($url)
	{
		throw new ModuleException($this, "amOnSubdomain is not implemented, use \$I->amOnPage(\$url); instead");
	}

	public function seeOptionIsSelected($opt, $val)
	{
		throw new ModuleException($this, "seeOptionIsSelected is not implemented; use \$I->seeElement instead");
	}

	public function seeInFormFields()
	{
		throw new ModuleException($this, "seeInFormFields is not implemented; use \$I->seeElement instead");
	}

	public function seeLink()
	{
		throw new ModuleException($this, "seeLink is not implemented; use \$I->seeElement instead");
	}

	public function seeInSource($expected)
	{
		$this->sendCommand('seeInSource', [$expected]);
	}

	public function dontSeeInSource($expected)
	{
		$this->sendCommand('dontSeeInSource', [$expected]);
	}

	/**
	 * {{> amOnPage }}
	 */
	public function amOnPage(string $url): void
	{
		$this->sendCommand('amOnPage', [$url]);
	}

	/**
	 * Alias for amOnPage
	 *
	 * @param string $url
	 * @return void
	 */
	public function amOnUrl(string $url): void
	{
		$this->sendCommand('amOnPage', [$url]);
	}

	/**
	 * {{> resizeWindow }}
	 */
	public function resizeWindow(int $width, int $height): void
	{
		$this->sendCommand('resizeWindow', [$width, $height]);
	}

	/**
	 * Set headers for all next requests
	 *
	 * ```php
	 * $I->setPlaywrightRequestHeaders([
	 *     'X-Sent-By' => 'CodeceptJS',
	 * ]);
	 * ```
	 *
	 * @param array $customHeaders headers to set
	 */
	public function setPlaywrightRequestHeaders(array $customHeaders): void
	{
		$this->sendCommand('setPlaywrightRequestHeaders', [$customHeaders]);
	}

	public function moveMouseOver($locator, $offsetX = 0, $offsetY = 0)
	{
		return $this->sendCommand('moveCursorTo', [$locator, $offsetX, $offsetY]);
	}

	public function focus($locator, $options = [])
	{
		return $this->sendCommand('focus', [$locator, $options]);
	}

	public function blur($locator, $options = [])
	{
		return $this->sendCommand('blur', [$locator, $options]);
	}

	public function grabCheckedElementStatus($locator, $options = [])
	{
		return $this->sendCommand('grabCheckedElementStatus', [$locator, $options]);
	}

	public function grabDisabledElementStatus($locator, $options = [])
	{
		return $this->sendCommand('grabDisabledElementStatus', [$locator, $options]);
	}

	public function dragAndDrop($srcElement, $destElement, $options = null)
	{
		return $this->sendCommand('dragAndDrop', [$srcElement, $destElement, $options]);
	}

	public function restartBrowser($contextOptions = null)
	{
		return $this->sendCommand('restartBrowser', [$contextOptions]);
	}

	public function reloadPage()
	{
		return $this->sendCommand('refreshPage');
	}

	public function replayFromHar($harFilePath, $opts = null)
	{
		return $this->sendCommand('replayFromHar', [$harFilePath, $opts]);
	}

	public function scrollPageToTop()
	{
		return $this->sendCommand('scrollPageToTop');
	}

	public function scrollPageToBottom()
	{
		return $this->sendCommand('scrollPageToBottom');
	}

	public function scrollTo($locator, $offsetX = 0, $offsetY = 0)
	{
		return $this->sendCommand('scrollTo', [$locator, $offsetX, $offsetY]);
	}

	public function seeInTitle($text)
	{
		return $this->sendCommand('seeInTitle', [$text]);
	}

	public function grabPageScrollPosition()
	{
		return $this->sendCommand('grabPageScrollPosition');
	}

	public function seeTitleEquals($text)
	{
		return $this->sendCommand('seeTitleEquals', [$text]);
	}

	public function dontSeeInTitle($text)
	{
		return $this->sendCommand('dontSeeInTitle', [$text]);
	}

	public function grabTitle()
	{
		return $this->sendCommand('grabTitle');
	}

	public function switchToNextTab($num = 1)
	{
		return $this->sendCommand('switchToNextTab', [$num]);
	}

	public function switchToPreviousTab($num = 1)
	{
		return $this->sendCommand('switchToPreviousTab', [$num]);
	}

	public function closeTab()
	{
		return $this->sendCommand('closeCurrentTab');
	}

	public function closeOtherTabs()
	{
		return $this->sendCommand('closeOtherTabs');
	}

	public function openNewTab($options = null)
	{
		return $this->sendCommand('openNewTab', [$options]);
	}

	public function grabNumberOfOpenTabs()
	{
		return $this->sendCommand('grabNumberOfOpenTabs');
	}

	public function seeNumberOfTabs($expected)
	{
		$actual = $this->sendCommand('grabNumberOfOpenTabs');
		$this->assertEquals($expected, $actual, "Number of tabs expected $expected but actual $actual");
	}

	public function seeElement($locator, $attrs = null)
	{
		if ($attrs) {
			throw new ModuleException($this, "seeElement doesn't accept second param. Use CSS or XPath instead");
		}
		return $this->sendCommand('seeElement', [$locator]);
	}

	public function dontSeeElement($locator, $attrs = null)
	{
		if ($attrs) {
			throw new ModuleException($this, "seeElement doesn't accept second param. Use CSS or XPath instead");
		}

		return $this->sendCommand('dontSeeElement', [$locator]);
	}

	public function seeElementInDOM($locator)
	{
		return $this->sendCommand('seeElementInDOM', [$locator]);
	}

	public function dontSeeElementInDOM($locator)
	{
		return $this->sendCommand('dontSeeElementInDOM', [$locator]);
	}

	public function handleDownloads($fileName)
	{
		return $this->sendCommand('handleDownloads', [$fileName]);
	}

	public function click($locator, $context = null, $options = [])
	{
		return $this->sendCommand('click', [$locator, $context, $options]);
	}

	public function clickWithLeftButton($locator, $x, $y)
	{
		return $this->sendCommand('click', [$locator, null, ['position' => ['x' => $x, 'y' => $y]]]);
	}

	public function clickWithRightButton($locator, $x, $y)
	{
		return $this->sendCommand('click', [$locator, null, [
			'button' => 'right', 'position' => ['x' => $x, 'y' => $y]]
		]);
	}

	public function forceClick($locator, $context = null)
	{
		return $this->sendCommand('forceClick', [$locator, $context]);
	}

	public function doubleClick($locator, $context = null)
	{
		return $this->sendCommand('doubleClick', [$locator, $context]);
	}

	public function rightClick($locator, $context = null)
	{
		return $this->sendCommand('rightClick', [$locator, $context]);
	}

	public function checkOption($field, $context = null, $options = ['force' => true])
	{
		return $this->sendCommand('checkOption', [$field, $context, $options]);
	}

	public function uncheckOption($field, $context = null, $options = ['force' => true])
	{
		return $this->sendCommand('uncheckOption', [$field, $context, $options]);
	}

	public function seeCheckboxIsChecked($field)
	{
		return $this->sendCommand('seeCheckboxIsChecked', [$field]);
	}

	public function dontSeeCheckboxIsChecked($field)
	{
		return $this->sendCommand('dontSeeCheckboxIsChecked', [$field]);
	}

	public function pressKeyDown($key)
	{
		return $this->sendCommand('pressKeyDown', [$key]);
	}

	public function pressKeyUp($key)
	{
		return $this->sendCommand('pressKeyUp', [$key]);
	}

	public function pressKey($key)
	{
		return $this->sendCommand('pressKey', [$key]);
	}

	public function type($keys, $delay = null)
	{
		return $this->sendCommand('type', [$keys, $delay]);
	}

	public function fillField($field, $value)
	{
		return $this->sendCommand('fillField', [$field, $value]);
	}

	public function clearField($locator, $options = [])
	{
		return $this->sendCommand('clearField', [$locator, $options]);
	}

	public function appendField($field, $value)
	{
		return $this->sendCommand('appendField', [$field, $value]);
	}

	public function seeInField($field, $value)
	{
		return $this->sendCommand('seeInField', [$field, $value]);
	}

	public function dontSeeInField($field, $value)
	{
		return $this->sendCommand('dontSeeInField', [$field, $value]);
	}

	public function attachFile($locator, $pathToFile)
	{
		return $this->sendCommand('attachFile', [$locator, $pathToFile]);
	}

	public function selectOption($select, $option)
	{
		return $this->sendCommand('selectOption', [$select, $option]);
	}

	public function grabNumberOfVisibleElements($locator)
	{
		return $this->sendCommand('grabNumberOfVisibleElements', [$locator]);
	}

	public function seeInCurrentUrl($uri)
	{
		return $this->sendCommand('seeInCurrentUrl', [$uri]);
	}

	public function dontSeeInCurrentUrl($uri)
	{
		return $this->sendCommand('dontSeeInCurrentUrl', [$uri]);
	}

	public function seeCurrentUrlEquals($uri)
	{
		return $this->sendCommand('seeCurrentUrlEquals', [$uri]);
	}

	public function seeCurrentUrlMatches($regexp)
	{
		$url = $this->sendCommand('grabCurrentUrl');

		$this->assertMatchesRegularExpression($regexp, $url, 'URL doesn\'t match the regular expression');
	}

	public function dontSeeCurrentUrlEquals($uri)
	{
		return $this->sendCommand('dontSeeCurrentUrlEquals', [$uri]);
	}

	public function see($text, $context = null)
	{
		return $this->sendCommand('see', [$text, $context]);
	}

	public function seeTextEquals($text, $context = null)
	{
		return $this->sendCommand('seeTextEquals', [$text, $context]);
	}

	public function dontSee($text, $context = null)
	{
		return $this->sendCommand('dontSee', [$text, $context]);
	}

	public function grabPageSource()
	{
		return $this->sendCommand('grabSource');
	}

	public function grabBrowserLogs()
	{
		return $this->sendCommand('grabBrowserLogs');
	}

	public function grabFromCurrentUrl()
	{
		return $this->sendCommand('grabCurrentUrl');
	}

	public function seeInPageSource($raw)
	{
		return $this->sendCommand('seeInSource', [$raw]);
	}

	public function dontSeeInPageSource($raw)
	{
		return $this->sendCommand('dontSeeInSource', [$raw]);
	}

	public function seeNumberOfElements($selector, $expected)
	{
		return $this->sendCommand('seeNumberOfElements', [$selector, $expected]);
	}

	public function seeNumberOfVisibleElements($locator, $num)
	{
		return $this->sendCommand('seeNumberOfVisibleElements', [$locator, $num]);
	}

	public function setCookie($cookie, $value = null)
	{
		if (is_string($cookie) && $value) {
			$cookie = ['name' => $cookie, 'value' => $value, 'url' => $this->config['url']];
		}
		return $this->sendCommand('setCookie', [$cookie]);
	}

	public function resetCookie($cookie = null)
	{
		$result = $this->sendCommand('clearCookie', [$cookie]);
		$this->setShardCookie();
		return $result;
	}

	public function seeCookie($name)
	{
		return $this->sendCommand('seeCookie', [$name]);
	}

	public function dontSeeCookie($name)
	{
		return $this->sendCommand('dontSeeCookie', [$name]);
	}

	public function grabCookie($name)
	{
		$cookie = $this->sendCommand('grabCookie', [$name]);
		if (is_array($cookie)) {
			return $cookie['value'];
		}
		return $cookie;
	}

	public function clearCookie()
	{
		$result = $this->sendCommand('clearCookie');
		$this->setShardCookie();
		return $result;
	}

	public function executeJS($fn, $arg = null)
	{
		return $this->sendCommand('executeScript', [$fn, $arg]);
	}

	public function grabTextFrom($locator)
	{
		return $this->sendCommand('grabTextFrom', [$locator]);
	}

	public function grabMultiple($locator, $attribute = null)
	{
		if ($attribute) {
			return $this->sendCommand('grabAttributeFromAll', [$locator, $attribute]);
		}
		return $this->sendCommand('grabTextFromAll', [$locator]);
	}

	public function grabValueFrom($locator)
	{
		return $this->sendCommand('grabValueFrom', [$locator]);
	}

	public function grabValueFromAll($locator)
	{
		return $this->sendCommand('grabValueFromAll', [$locator]);
	}

	public function grabHTMLFrom($locator)
	{
		return $this->sendCommand('grabHTMLFrom', [$locator]);
	}

	public function grabHTMLFromAll($locator)
	{
		return $this->sendCommand('grabHTMLFromAll', [$locator]);
	}

	public function grabCssPropertyFrom($locator, $cssProperty)
	{
		return $this->sendCommand('grabCssPropertyFrom', [$locator, $cssProperty]);
	}

	public function grabCssPropertyFromAll($locator, $cssProperty)
	{
		return $this->sendCommand('grabCssPropertyFromAll', [$locator, $cssProperty]);
	}

	public function seeCssPropertiesOnElements($locator, $cssProperties)
	{
		return $this->sendCommand('seeCssPropertiesOnElements', [$locator, $cssProperties]);
	}

	public function seeAttributesOnElements($locator, $attributes)
	{
		return $this->sendCommand('seeAttributesOnElements', [$locator, $attributes]);
	}

	public function dragSlider($locator, $offsetX = 0)
	{
		return $this->sendCommand('dragSlider', [$locator, $offsetX]);
	}

	public function grabAttributeFrom($locator, $attr)
	{
		return $this->sendCommand('grabAttributeFrom', [$locator, $attr]);
	}

	public function grabAttributeFromAll($locator, $attr)
	{
		return $this->sendCommand('grabAttributeFromAll', [$locator, $attr]);
	}

	public function makeElementScreenshot($locator, $fileName)
	{
		return $this->sendCommand('saveElementScreenshot', [$locator, $fileName]);
	}

	public function makeScreenshot($fileName, $fullPage = null)
	{
		return $this->sendCommand('saveScreenshot', [$fileName, $fullPage]);
	}

	public function makeApiRequest($method, $url, $options = null)
	{
		return $this->sendCommand('makeApiRequest', [$method, $url, $options]);
	}

	public function wait($sec)
	{
		return $this->sendCommand('wait', [$sec]);
	}

	public function waitForEnabled($locator, $sec = null)
	{
		return $this->sendCommand('waitForEnabled', [$locator, $sec]);
	}

	public function waitForDisabled($locator, $sec = null)
	{
		return $this->sendCommand('waitForDisabled', [$locator, $sec]);
	}

	public function waitForValue($field, $value, $sec = null)
	{
		return $this->sendCommand('waitForValue', [$field, $value, $sec]);
	}

	public function waitNumberOfVisibleElements($locator, $num, $sec = null)
	{
		return $this->sendCommand('waitNumberOfVisibleElements', [$locator, $num, $sec]);
	}

	public function waitForElement($locator, $sec = null)
	{
		return $this->sendCommand('waitForElement', [$locator, $sec]);
	}

	public function waitForElementVisible($locator, $sec = null)
	{
		return $this->sendCommand('waitForVisible', [$locator, $sec]);
	}

	public function waitForElementNotVisible($locator, $sec = null)
	{
		return $this->sendCommand('waitForInvisible', [$locator, $sec]);
	}

	public function waitToHide($locator, $sec = null)
	{
		return $this->sendCommand('waitToHide', [$locator, $sec]);
	}

	public function waitForText($text, $sec = null, $context = null)
	{
		return $this->sendCommand('waitForText', [$text, $sec, $context]);
	}

	public function waitForRequest($urlOrPredicate, $sec = null)
	{
		return $this->sendCommand('waitForRequest', [$urlOrPredicate, $sec]);
	}

	public function waitForResponse($urlOrPredicate, $sec = null)
	{
		return $this->sendCommand('waitForResponse', [$urlOrPredicate, $sec]);
	}

	public function switchToIFrame($locator = null)
	{
		return $this->sendCommand('switchTo', [$locator]);
	}

	/**
	 * Čeká, až výraz v prohlížeči vrátí pravdivou hodnotu. Playwright waitForFunction výraz po prvním nesplněném
	 * vyhodnocení opakuje přes eval ve stránce, což CSP bez 'unsafe-eval' zablokuje - polling proto běží tady přes
	 * executeJS (page.evaluate přes CDP, na který se CSP nevztahuje). Výjimka při vyhodnocení (stránka se zrovna
	 * přenačítá) se opakuje, po vypršení se vyhodí poslední.
	 *
	 * @param string|mixed $fn
	 * @param mixed $argsOrSec argumenty, nebo počet sekund
	 * @param int|float|null $sec
	 */
	public function waitForJS($fn, $argsOrSec = null, $sec = null)
	{
		if (!is_string($fn)) {
			return $this->sendCommand('waitForFunction', [$fn, $argsOrSec, $sec]);
		}
		$timeout = (float) ($sec ?? (is_numeric($argsOrSec) ? $argsOrSec : 1));
		$args = is_numeric($argsOrSec) && $sec === null ? null : $argsOrSec;
		$deadline = microtime(true) + $timeout;
		$error = null;
		do {
			try {
				$result = $this->executeJS($fn, $args);
				if ($result) {
					return $result;
				}
				$error = null;
			} catch (\Throwable $e) {
				$error = $e;
			}
			usleep(100_000);
		} while (microtime(true) < $deadline);
		throw $error ?? new AssertionFailedError(sprintf('Výraz "%s" nebyl do %s s splněn', $fn, $timeout));
	}

	public function waitForNavigation($options = [])
	{
		return $this->sendCommand('waitForNavigation', [$options]);
	}

	public function waitForURL($url, $options = [])
	{
		return $this->sendCommand('waitForURL', [$url, $options]);
	}

	public function waitForDetached($locator, $sec = null)
	{
		return $this->sendCommand('waitForDetached', [$locator, $sec]);
	}

	public function waitForElementClickable($locator, $sec = null)
	{
		return $this->sendCommand('waitForClickable', [$locator, $sec]);
	}

	public function waitForCookie($name, $sec = null)
	{
		return $this->sendCommand('waitForCookie', [$name, $sec]);
	}

	public function grabDataFromPerformanceTiming()
	{
		return $this->sendCommand('grabDataFromPerformanceTiming');
	}

	public function grabElementBoundingRect($locator, $prop)
	{
		return $this->sendCommand('grabElementBoundingRect', [$locator, $prop]);
	}

	public function mockRoute($url, $handler = null)
	{
		return $this->sendCommand('mockRoute', [$url, $handler]);
	}

	public function stopMockingRoute($url, $handler = null)
	{
		return $this->sendCommand('stopMockingRoute', [$url, $handler]);
	}

	public function startRecordingTraffic()
	{
		return $this->sendCommand('startRecordingTraffic');
	}

	public function blockTraffic($urls)
	{
		return $this->sendCommand('blockTraffic', [$urls]);
	}

	public function mockTraffic($urls, $responseString, $contentType = 'application/json')
	{
		return $this->sendCommand('mockTraffic', [$urls, $responseString, $contentType]);
	}

	public function flushNetworkTraffics()
	{
		return $this->sendCommand('flushNetworkTraffics');
	}

	public function stopRecordingTraffic()
	{
		return $this->sendCommand('stopRecordingTraffic');
	}

	public function grabTrafficUrl($urlMatch)
	{
		return $this->sendCommand('grabTrafficUrl', [$urlMatch]);
	}

	public function grabRecordedNetworkTraffics()
	{
		return $this->sendCommand('grabRecordedNetworkTraffics');
	}

	public function acceptPopup()
	{
		return $this->sendCommand('acceptPopup');
	}

	public function cancelPopup()
	{
		return $this->sendCommand('cancelPopup');
	}

	public function seeInPopup($text)
	{
		return $this->sendCommand('seeInPopup', [$text]);
	}

	public function seeTraffic($params)
	{
		return $this->sendCommand('seeTraffic', [$params]);
	}

	public function dontSeeTraffic($params)
	{
		return $this->sendCommand('dontSeeTraffic', [$params]);
	}

	public function startRecordingWebSocketMessages()
	{
		return $this->sendCommand('startRecordingWebSocketMessages');
	}

	public function stopRecordingWebSocketMessages()
	{
		return $this->sendCommand('stopRecordingWebSocketMessages');
	}

	public function grabWebSocketMessages()
	{
		return $this->sendCommand('grabWebSocketMessages');
	}

	public function flushWebSocketMessages()
	{
		return $this->sendCommand('flushWebSocketMessages');
	}

	public function grabMetrics()
	{
		return $this->sendCommand('grabMetrics');
	}

	private function checkConsoleErrors(): void
	{
		$errors = [];
		// grabBrowserLogs vrací ConsoleMessage Playwrightu serializované do JSON, data jsou v _event; server je po
		// přečtení zahodí, každý krok tak vidí jen svoje
		foreach ((array) $this->grabBrowserLogs() as $log) {
			$event = $log['_event'] ?? [];
			if (($event['type'] ?? null) === 'error') {
				$errors[] = trim(($event['text'] ?? '') . ' ' . ($event['location']['url'] ?? ''));
			}
		}
		$errors = array_values(array_unique($errors));

		// chyba odpovídající očekávání ho spotřebuje (všechny její výskyty v tomto kroku)
		$unexpected = [];
		foreach ($errors as $error) {
			$matched = false;
			foreach ($this->expectedConsoleErrors as $i => $pattern) {
				if (preg_match($pattern, $error)) {
					unset($this->expectedConsoleErrors[$i]);
					$this->usedConsoleErrors[] = $pattern;
					$matched = true;
					break;
				}
			}
			if (!$matched && !array_filter($this->usedConsoleErrors, static fn(string $pattern): bool => (bool) preg_match($pattern, $error))) {
				$unexpected[] = $error;
			}
		}
		$this->expectedConsoleErrors = array_values($this->expectedConsoleErrors);
		$this->usedConsoleErrors = [];

		if ($unexpected) {
			throw new AssertionFailedError('Chyba v konzoli prohlížeče na ' . $this->_getPageUrl() . ":\n" . implode("\n", $unexpected));
		}
	}

	private static function getShard(): ?string
	{
		$shard = getenv('TEST_SHARD');
		return $shard === false || $shard === '' ? null : $shard;
	}

	/**
	 * Cookie test_shard, podle které aplikace vybere data části suity. Patří jednomu hostu - aplikace na dalším
	 * hostu by bez ní četla data základní testovací DB, proto i pro adresy z shardCookieUrls.
	 */
	private function setShardCookie(): void
	{
		$shard = self::getShard();
		if ($shard === null) {
			return;
		}
		$urls = array_unique([$this->config['url'], ...(array) $this->config['shardCookieUrls']]);
		foreach ($urls as $url) {
			$this->setCookie(['name' => 'test_shard', 'value' => $shard, 'url' => $url]);
		}
	}

	/**
	 * @param array<mixed> $arguments
	 */
	private function sendCommand(string $command, array $arguments = [], string $endpoint = '/command'): mixed
	{
		$data = json_encode(['command' => $command, 'arguments' => $arguments], JSON_THROW_ON_ERROR);

		$ch = curl_init($this->config['pw_server'] . $endpoint);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $data,
			CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
			CURLOPT_TIMEOUT => (int) $this->config['pw_timeout'],
		]);

		if ($this->config['pw_debug']) {
			$this->debugSection('PW Command', $data);
		}

		$result = curl_exec($ch);
		if ($result === false) {
			throw new ModuleException($this, "Playwright server {$this->config['pw_server']} did not respond: " . curl_error($ch));
		}

		$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$json = json_decode($result, true);

		if ($status >= 400 || !is_array($json)) {
			if ($this->config['pw_debug']) {
				$this->debugSection('PW Error', $result);
			}
			$message = is_array($json) && isset($json['message']) ? $json['message'] : "Error for $endpoint $command (HTTP $status)";
			// chyba akce (nenalezený prvek, nesplněná podmínka) shodí test jako aserce, chyba serveru (neinicializovaný,
			// neznámý příkaz) jako chyba modulu
			if ($status === 500 && $endpoint === '/command') {
				throw new AssertionFailedError($message);
			}
			throw new ModuleException($this, $message);
		}

		if (isset($json['test'])) {
			$this->currentTest = $json['test'];
		}

		if ($this->config['pw_debug'] && isset($json['result'])) {
			$this->debugSection('PW Result', $json['result']);
		}

		return $json['result'] ?? null;
	}
}
