<?php

declare(strict_types=1);

namespace Tests\Shard;

use Tests\Support\ShardTester;

/**
 * Běží s TEST_SHARD=1 - server je dostupný i jako server_1, aplikace i jako testapp-portal (další host aplikace).
 */
class ShardCest
{
	public function sendsShardCookie(ShardTester $I): void
	{
		$I->amOnPage('/');
		$I->see('"test_shard":"1"', '#cookies');
	}

	public function keepsShardCookieAfterClearCookie(ShardTester $I): void
	{
		$I->amOnPage('/');
		$I->clearCookie();
		$I->amOnPage('/');
		$I->see('"test_shard":"1"', '#cookies');
	}

	public function sendsShardCookieToOtherHost(ShardTester $I): void
	{
		$I->amOnUrl('http://testapp-portal:8000/');
		$I->see('"test_shard":"1"', '#cookies');
	}
}
