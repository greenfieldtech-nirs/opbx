<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\CxmlBuilder\CxmlBuilder;
use PHPUnit\Framework\TestCase;

class CxmlBuilderTest extends TestCase
{
    public function test_dial_extension_generates_valid_cxml(): void
    {
        $sipUri = 'sip:1001@example.com';
        $cxml = CxmlBuilder::dialExtension($sipUri, 30);

        $this->assertStringContainsString('<Response>', $cxml);
        $this->assertStringContainsString('<Dial', $cxml);
        $this->assertStringContainsString('<Sip>'.$sipUri.'</Sip>', $cxml);
        $this->assertStringContainsString('timeout="30"', $cxml);
    }

    public function test_dial_extension_hangs_up_right_after_the_dial(): void
    {
        $cxml = CxmlBuilder::dialExtension('sip:1001@example.com', 30);

        $this->assertMatchesRegularExpression('#</Dial><Hangup/></Response>#', preg_replace('/>\s+</', '><', $cxml));
        $this->assertDoesNotMatchRegularExpression('#<Dial[^>]*\saction=#', $cxml);
    }

    private function compact(string $cxml): string
    {
        return trim(preg_replace('/>\s+</', '><', $cxml));
    }

    public function test_dials_without_action_end_with_hangup_only(): void
    {
        $withoutAction = [
            CxmlBuilder::simpleDial('+15551234567'),
            CxmlBuilder::dialService('https://example.com/ai'),
            CxmlBuilder::dialServiceProvider('retell', '+12127773456'),
            CxmlBuilder::dialRingGroup(['sip:1001@example.com'], 30),
        ];

        foreach ($withoutAction as $cxml) {
            $this->assertStringEndsWith('</Dial><Hangup/></Response>', $this->compact($cxml));
            $this->assertStringNotContainsString('<Pause', $cxml);
        }
    }

    public function test_dials_with_action_pause_before_hangup(): void
    {
        $withAction = [
            CxmlBuilder::dialServiceProviderWithAction('retell', '+12127773456', 'https://example.com/cb'),
            CxmlBuilder::dialRingGroup(['sip:1001@example.com'], 30, 'https://example.com/cb'),
        ];

        foreach ($withAction as $cxml) {
            $this->assertStringEndsWith('</Dial><Pause length="3"/><Hangup/></Response>', $this->compact($cxml));
        }
    }

    public function test_end_call_after_dial_appends_pause_only_when_dial_has_action(): void
    {
        $plain = $this->compact((new CxmlBuilder)->endCallAfterDial()->build());
        $withAction = $this->compact((new CxmlBuilder)->endCallAfterDial(true)->build());

        $this->assertStringContainsString('<Hangup/>', $plain);
        $this->assertStringNotContainsString('<Pause', $plain);
        $this->assertStringContainsString('<Pause length="3"/><Hangup/>', $withAction);
    }

    public function test_dial_ring_group_generates_valid_cxml(): void
    {
        $sipUris = [
            'sip:1001@example.com',
            'sip:1002@example.com',
            'sip:1003@example.com',
        ];

        $cxml = CxmlBuilder::dialRingGroup($sipUris, 45);

        $this->assertStringContainsString('<Response>', $cxml);
        $this->assertStringContainsString('<Dial', $cxml);
        $this->assertStringContainsString('timeout="45"', $cxml);

        foreach ($sipUris as $uri) {
            $this->assertStringContainsString('<Sip>'.$uri.'</Sip>', $cxml);
        }
    }

    public function test_busy_response_generates_valid_cxml(): void
    {
        $message = 'All agents are busy.';
        $cxml = CxmlBuilder::busy($message);

        $this->assertStringContainsString('<Response>', $cxml);
        $this->assertStringContainsString('<Say>'.$message.'</Say>', $cxml);
        $this->assertStringContainsString('<Hangup/>', $cxml);
    }

    public function test_record_beeps_and_reports_to_one_url(): void
    {
        $cxml = (new CxmlBuilder)->record('https://example.com/recorded?sd=a&sig=b')->build();

        $this->assertStringContainsString(
            '<Record action="https://example.com/recorded?sd=a&amp;sig=b" recordingStatusCallback="https://example.com/recorded?sd=a&amp;sig=b" timeout="10" playBeep="true"/>',
            $cxml,
        );
    }

    public function test_dial_extension_with_an_action_pauses_before_the_hangup(): void
    {
        $cxml = CxmlBuilder::dialExtension('1001', 30, action: 'https://example.com/cb');

        $this->assertStringContainsString('action="https://example.com/cb"', $cxml);
        $this->assertStringEndsWith('</Dial><Pause length="3"/><Hangup/></Response>', $this->compact($cxml));
    }

    public function test_builder_chains_multiple_verbs(): void
    {
        $builder = new CxmlBuilder;
        $cxml = $builder
            ->say('Welcome to our PBX')
            ->dial('sip:1001@example.com', 30)
            ->build();

        $this->assertStringContainsString('<Say>Welcome to our PBX</Say>', $cxml);
        $this->assertStringContainsString('<Dial', $cxml);
    }

    public function test_phone_number_generates_number_element(): void
    {
        $builder = new CxmlBuilder;
        $cxml = $builder
            ->dial('+1234567890')
            ->build();

        $this->assertStringContainsString('<Number>+1234567890</Number>', $cxml);
        $this->assertStringNotContainsString('<Sip>', $cxml);
    }

    public function test_dummy_ai_message_includes_metadata_comments(): void
    {
        $cxml = CxmlBuilder::dummyAiMessage([
            'key' => 'value',
            'key2' => 'value2',
        ]);

        $this->assertStringContainsString('<!-- metadata key="key" value="value" -->', $cxml);
        $this->assertStringContainsString('<!-- metadata key="key2" value="value2" -->', $cxml);
    }

    public function test_dummy_ai_message_omits_comments_when_metadata_empty(): void
    {
        $cxml = CxmlBuilder::dummyAiMessage([]);

        $this->assertStringNotContainsString('<!-- metadata', $cxml);
    }

    public function test_dial_with_trunks_attribute(): void
    {
        $builder = new CxmlBuilder;
        $cxml = $builder
            ->dial('sip:1001@example.com', 30, null, 'trunk1,trunk2')
            ->build();

        $this->assertStringContainsString('<Dial', $cxml);
        $this->assertStringContainsString('trunks="trunk1,trunk2"', $cxml);
        $this->assertStringContainsString('<Sip>sip:1001@example.com</Sip>', $cxml);
    }

    public function test_simple_dial_with_trunks(): void
    {
        $cxml = CxmlBuilder::simpleDial('+1234567890', null, 30, 'trunk1');

        $this->assertStringContainsString('<Dial', $cxml);
        $this->assertStringContainsString('trunks="trunk1"', $cxml);
        $this->assertStringContainsString('<Number>+1234567890</Number>', $cxml);
    }

    public function test_dial_service_provider_includes_sip_headers(): void
    {
        $cxml = CxmlBuilder::dialServiceProvider('retell', '+12127773456', [
            'X-key' => 'value',
            'X-key2' => 'value2',
        ]);

        $this->assertStringContainsString('<Header name="X-key" value="value"/>', $cxml);
        $this->assertStringContainsString('<Header name="X-key2" value="value2"/>', $cxml);
        $this->assertStringContainsString('<Service provider="retell">+12127773456</Service>', $cxml);
    }

    public function test_dial_service_provider_with_action_includes_sip_headers(): void
    {
        $cxml = CxmlBuilder::dialServiceProviderWithAction('retell', '+12127773456', 'https://example.com/callback', [
            'X-key' => 'value',
        ]);

        $this->assertStringContainsString('action="https://example.com/callback"', $cxml);
        $this->assertStringContainsString('<Header name="X-key" value="value"/>', $cxml);
    }

    public function test_dial_service_includes_sip_headers(): void
    {
        $cxml = CxmlBuilder::dialService('https://example.com/ai', 'token', [], ['X-key' => 'value']);

        $this->assertStringContainsString('<Header name="X-key" value="value"/>', $cxml);
        $this->assertStringContainsString('<Service token="token">https://example.com/ai</Service>', $cxml);
    }

    public function test_sip_headers_omitted_when_empty(): void
    {
        $cxml = CxmlBuilder::dialServiceProvider('retell', '+12127773456', []);

        $this->assertStringNotContainsString('<Header', $cxml);
    }

    public function test_simple_dial_emits_caller_id_and_caller_name(): void
    {
        $cxml = CxmlBuilder::simpleDial('+15551234567', '+18005551000', null, 'trunk-a', 'Acme Corp');

        $this->assertStringContainsString('callerId="+18005551000"', $cxml);
        $this->assertStringContainsString('callerName="Acme Corp"', $cxml);
        $this->assertStringContainsString('trunks="trunk-a"', $cxml);
        $this->assertStringContainsString('<Number>+15551234567</Number>', $cxml);
    }

    public function test_simple_dial_omits_caller_attributes_when_null(): void
    {
        $cxml = CxmlBuilder::simpleDial('+15551234567');

        $this->assertStringNotContainsString('callerId=', $cxml);
        $this->assertStringNotContainsString('callerName=', $cxml);
    }

    public function test_simple_dial_emits_caller_name_without_caller_id(): void
    {
        // "Unknown" case: callerName set, callerId omitted.
        $cxml = CxmlBuilder::simpleDial('+15551234567', null, null, 'trunk-a', 'Unknown');

        $this->assertStringNotContainsString('callerId=', $cxml);
        $this->assertStringContainsString('callerName="Unknown"', $cxml);
    }
}
