<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Models\BlockedCallLog;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\InboundBlacklist;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-094: a blacklisted caller with "torment" is held in a conference room for a limited time. */
final class BlacklistTormentTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'torment-key';

    private const DID = '+12025550111';

    private const CALLER = '+15550107403';

    /** @return array<string, array{int, ?string}> */
    public static function musicTimeouts(): array
    {
        return ['30 seconds' => [30, '30'], 'zero sets no limit' => [0, null]];
    }

    #[DataProvider('musicTimeouts')]
    public function test_tormented_caller_is_held_in_a_room_and_then_hung_up(int $timeout, ?string $timeLimit): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $org->id,
            'domain_name' => 'torment.example.com',
            'domain_requests_api_key' => self::API_KEY,
        ]);
        DidNumber::factory()->create(['organization_id' => $org->id, 'phone_number' => self::DID, 'status' => 'active']);
        InboundBlacklist::create([
            'organization_id' => $org->id, 'match_type' => 'exact', 'caller_id_pattern' => self::CALLER,
            'is_global' => true, 'rejection_strategy' => 'torment', 'status' => 'active',
            'torment_room_prefix' => 'trap', 'torment_music_timeout' => $timeout,
        ]);

        $xml = $this->postJson(
            route('voice.route', [], false),
            [
                'CallSid' => 'CA-torment', 'Session' => 'CA-torment', 'Domain' => 'torment.example.com',
                'From' => self::CALLER, 'To' => self::DID, 'Direction' => 'inbound',
            ],
            ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'],
        )->assertOk()->getContent();

        $response = simplexml_load_string($xml);
        $verbs = [];
        foreach ($response->children() as $verb) {
            $verbs[] = $verb->getName();
        }
        $room = (string) $response->Dial->Conference;

        $this->assertSame(['Dial', 'Hangup'], $verbs);
        $this->assertSame($timeLimit, isset($response->Dial['timeLimit']) ? (string) $response->Dial['timeLimit'] : null);
        $this->assertNull($response->Dial['timeout']);
        $this->assertMatchesRegularExpression('/^trap_[0-9a-f]{12}$/', $room);
        $this->assertSame('true', (string) $response->Dial->Conference['holdMusic']);
        $this->assertSame('true', (string) $response->Dial->Conference['startConferenceOnEnter']);
        $this->assertSame($room, BlockedCallLog::withoutGlobalScopes()->value('torment_room_id'));
    }
}
