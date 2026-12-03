<?php

namespace Tests\Feature;

use App\Enums\Continent;
use App\Enums\GroupStatus;
use DateTimeZone;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Testing\Assert;
use Tests\TestCase;

class GroupsJsonTest extends TestCase
{
	public function test_json_is_valid(): void
	{
		// We need to make requests to domains to verify that they exist
		Http::preventStrayRequests(false);
		
		$json = json_decode(file_get_contents(base_path('groups.json')), true);
		$base_json = $this->baseGroupsJson();
		
		foreach ($json as $domain => $config) {
			$this->assertValidLocation($config);
			
			$external = data_get($config, 'external', false);
			$assertion = $external ? $this->assertValidExternalGroup(...) : $this->assertValidGroup(...);
			$assertion($domain, $config, ! array_key_exists($domain, $base_json));
		}
	}
	
	protected function assertValidGroup(string $domain, array $config, bool $is_new): void
	{
		$this->assertValidDomain($domain, $is_new);
		
		Assert::assertNotEmpty(data_get($config, 'name'));
		Assert::assertNotEmpty(data_get($config, 'description'));
		
		if ($status = data_get($config, 'status')) {
			Assert::assertNotNull(GroupStatus::from($status));
		}
		
		if ($continent = data_get($config, 'continent')) {
			Assert::assertNotNull(Continent::from($continent));
		}
		
		if ($frequency = data_get($config, 'frequency')) {
			Assert::assertTrue(Str::contains($frequency, ['week', 'month', 'quarter', 'year']));
		}
		
		if ($bsky_url = data_get($config, 'bsky_url')) {
			Assert::assertEquals(200, Http::get($bsky_url)->status());
		}
	}
	
	protected function assertValidExternalGroup(string $domain, array $config, bool $is_new): void
	{
		$this->assertValidDomain($domain, $is_new);
		
		Assert::assertNotEmpty(data_get($config, 'name'));
	}
	
	/**
	 * PHP× only accepts in-person groups, so every group needs a physical location.
	 *
	 * @see https://github.com/phpx-foundation/website/issues/81
	 */
	protected function assertValidLocation(array $config): void
	{
		$latitude = data_get($config, 'latitude');
		$longitude = data_get($config, 'longitude');
		
		Assert::assertIsFloat($latitude);
		Assert::assertIsFloat($longitude);
		Assert::assertGreaterThanOrEqual(-90, $latitude);
		Assert::assertLessThanOrEqual(90, $latitude);
		Assert::assertGreaterThanOrEqual(-180, $longitude);
		Assert::assertLessThanOrEqual(180, $longitude);
		Assert::assertContains(data_get($config, 'timezone'), DateTimeZone::listIdentifiers());
	}
	
	protected function assertValidDomain($value, bool $check_dns): void
	{
		Assert::assertIsString($value, 'Domain must be a string.');
		Assert::assertTrue(false !== filter_var($value, FILTER_VALIDATE_DOMAIN), 'Domain format is invalid.');
		
		if (! $check_dns) {
			return;
		}
		
		$records = dns_get_record("{$value}.", DNS_A | DNS_AAAA);
		
		Assert::assertIsArray($records, "There aren't DNS records for $value");
		Assert::assertNotEmpty($records, "There aren't DNS records for $value");
	}
	
	/**
	 * Only domains that are new relative to this groups.json need to serve DNS, so that
	 * an existing group's domain lapsing doesn't fail unrelated PRs. If it can't be
	 * read, every domain is treated as new.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function baseGroupsJson(): array
	{
		$ref = getenv('GROUPS_JSON_BASE_REF') ?: 'origin/main';
		
		$result = Process::path(base_path())->run(['git', 'show', "{$ref}:groups.json"]);
		
		return $result->successful() ? json_decode($result->output(), true) : [];
	}
}
