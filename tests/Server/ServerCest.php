<?php

declare(strict_types=1);

namespace Tests\Server;

use Tests\Support\ServerTester;

/**
 * Protokol serveru přímo přes HTTP - stavy, do kterých se modul v běžném testu nedostane.
 */
class ServerCest
{
	private const SERVER = 'http://server:8191';

	public function _before(ServerTester $I): void
	{
		[$status] = $this->post('/init', ['arguments' => ['url' => 'http://testapp:8000', 'show' => false, 'output_dir' => codecept_output_dir()]]);
		$I->assertSame(200, $status);
		$this->post('/hook', ['command' => 'beforeSuite', 'arguments' => []]);
	}

	public function failedHookOfUnknownTest(ServerTester $I): void
	{
		[$status, $json] = $this->post('/hook', ['command' => 'failed', 'arguments' => ['id' => 'neznamy']]);
		$I->assertSame(200, $status, json_encode($json));
	}

	public function failedHookSavesScreenshot(ServerTester $I): void
	{
		$id = uniqid();
		$this->post('/hook', ['command' => 'before', 'arguments' => ['id' => $id, 'title' => 'test']]);
		[$status] = $this->post('/command', ['command' => 'amOnPage', 'arguments' => ['/']]);
		$I->assertSame(200, $status);

		[$status, $json] = $this->post('/hook', ['command' => 'failed', 'arguments' => ['id' => $id]]);
		$I->assertSame(200, $status, json_encode($json));
		$I->assertSame(codecept_output_dir() . "{$id}_failed.png", $json['test']['artifacts']['screenshot']);
		$I->assertFileExists($json['test']['artifacts']['screenshot']);

		[$status] = $this->post('/hook', ['command' => 'after', 'arguments' => ['id' => $id]]);
		$I->assertSame(200, $status);
	}

	public function beforeHookOfNewTestKeepsNoArtifacts(ServerTester $I): void
	{
		[$status, $json] = $this->post('/hook', ['command' => 'before', 'arguments' => ['id' => uniqid(), 'title' => 'test']]);
		$I->assertSame(200, $status, json_encode($json));
		$I->assertSame([], $json['test']['artifacts']);
	}

	public function unknownCommand(ServerTester $I): void
	{
		[$status, $json] = $this->post('/command', ['command' => 'neexistujici', 'arguments' => []]);
		$I->assertSame(400, $status);
		$I->assertSame('Unknown command neexistujici', $json['message']);
	}

	public function unknownHook(ServerTester $I): void
	{
		[$status] = $this->post('/hook', ['command' => 'neexistujici', 'arguments' => []]);
		$I->assertSame(400, $status);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{int, array<string, mixed>}
	 */
	private function post(string $endpoint, array $body): array
	{
		$ch = curl_init(self::SERVER . $endpoint);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
			CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
			CURLOPT_TIMEOUT => 60,
		]);
		$result = (string) curl_exec($ch);
		return [curl_getinfo($ch, CURLINFO_HTTP_CODE), (array) json_decode($result, true)];
	}
}
