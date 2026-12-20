<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\ExtensionType;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\IvrMenuOption;
use App\Models\Organization;
use App\Scopes\OrganizationScope;
use App\Services\RoutingSentryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** T-063: production caches in Redis; the stored category must keep its four-hour expiry there and be read by the follow-on request. */
final class OriginationCategoryRedisTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = 'cat-redis-session';

    private const API_KEY = 'cat-redis-key';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'redis']);
        Cache::forgetDriver('redis');
        Redis::del('ivr:call:'.self::SESSION);
        $this->org = Organization::factory()->create(['status' => 'active']);
        Cache::forget($this->key());
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => 'cat-redis.example.com',
            'domain_requests_api_key' => self::API_KEY, 'call_recording_mode' => 'internal',
        ]);
        $this->mock(RoutingSentryService::class, fn ($mock) => $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]));
    }

    protected function tearDown(): void
    {
        Cache::forget($this->key());
        Redis::del('ivr:call:'.self::SESSION);
        parent::tearDown();
    }

    private function key(): string
    {
        return 'callcategory:'.($this->org->id ?? 0).':'.self::SESSION;
    }

    /** @return array<string, string> */
    private function payload(array $overrides = []): array
    {
        return $overrides + ['CallSid' => self::SESSION, 'Session' => self::SESSION, 'Domain' => 'cat-redis.example.com'];
    }

    public function test_the_stored_category_expires_in_four_hours_and_is_read_by_the_follow_on_request(): void
    {
        $headers = ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'];
        $menu = IvrMenu::factory()->active()->create(['organization_id' => $this->org->id, 'max_turns' => 3]);
        $target = Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => ExtensionType::USER, 'status' => 'active', 'extension_number' => '2002', 'configuration' => [],
        ]);
        IvrMenuOption::create(['ivr_menu_id' => $menu->id, 'input_digits' => '1', 'description' => 'Two', 'destination_type' => 'extension', 'destination_id' => $target->id, 'priority' => 1]);
        Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => ExtensionType::IVR, 'status' => 'active',
            'extension_number' => '3000', 'configuration' => ['ivr_id' => $menu->id],
        ]);

        $this->postJson(route('voice.route'), $this->payload(['Direction' => 'subscriber', 'From' => '2001', 'To' => '3000']), $headers)->assertOk();

        $this->assertSame('internal', Cache::get($this->key()));
        $ttl = Cache::getStore()->connection()->ttl(config('cache.prefix').$this->key());
        $this->assertGreaterThan(14300, $ttl);
        $this->assertLessThanOrEqual(14400, $ttl);

        $xml = $this->postJson(route('voice.ivr-input', ['menu_id' => $menu->id], false), $this->payload(['Digits' => '1', 'Direction' => 'inbound', 'From' => '2001', 'To' => '3000']), $headers)
            ->assertOk()->getContent();

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringContainsString('record=', $xml, 'The follow-on leg must read the internal category back from Redis.');    }
}
