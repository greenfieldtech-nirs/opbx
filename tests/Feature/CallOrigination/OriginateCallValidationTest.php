<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\ExtensionType;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

final class OriginateCallValidationTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const EXTERNAL = '+12025550123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        $this->fakeProviderAccepts();
    }

    /** @param  array<string, mixed>  $body */
    private function refused(array $body, string $code, ?string $field, ?string $token = null): TestResponse
    {
        $response = $this->originate($token ?? $this->externalToken(), $body)
            ->assertStatus(422)
            ->assertJsonPath('error.code', $code);
        // unknown_extension names no leg (null details); every other 422 names its field.
        $field === null
            ? $this->assertNull($response->json('error.details'))
            : $response->assertJsonPath('error.details.field', $field);
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());

        return $response;
    }

    private function externalToken(): string
    {
        return $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ])[1];
    }

    /** @param  array<string, mixed>  $attributes */
    private function extension(string $number, array $attributes = [], ?Organization $org = null): Extension
    {
        return Extension::factory()->create(['organization_id' => ($org ?? $this->org)->id, 'extension_number' => $number] + $attributes);
    }

    public function test_a_missing_field_gets_the_validation_body(): void
    {
        $token = $this->grantedToken();

        $this->originate($token, ['destination' => '102'])->assertStatus(422)->assertJsonValidationErrors('origin');
        $this->originate($token, ['origin' => '101'])->assertStatus(422)->assertJsonValidationErrors('destination');
        $this->originate($token, ['origin' => '101', 'destination' => ''])->assertStatus(422)->assertJsonValidationErrors('destination');
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    /** @return array<string, array{string, string}> */
    public static function unclassifiableValues(): array
    {
        return [
            'letters' => ['abc', 'invalid_number'],
            'star code' => ['*101#', 'invalid_number'],
            'SIP URI' => ['sip:101@example.com', 'invalid_number'],
            'coach code' => ['spy_101', 'invalid_number'],
            'full-width digits' => ['１０１', 'invalid_number'],
            'bad E.164' => ['+123', 'invalid_number'],
            'no such extension' => ['999', 'unknown_extension'],
            'leading zero' => ['0501234', 'unknown_extension'],
        ];
    }

    #[DataProvider('unclassifiableValues')]
    public function test_an_unusable_value_is_refused_with_its_field_as_origin_and_as_destination(string $value, string $code): void
    {
        $named = $code === 'unknown_extension';
        $this->refused(['origin' => $value, 'destination' => '102'], $code, $named ? null : 'origin');
        $this->refused(['origin' => '101', 'destination' => $value], $code, $named ? null : 'destination');
    }

    public function test_a_padded_extension_is_normalized_and_placed(): void
    {
        $this->originate($this->grantedToken(), ['origin' => ' 101 ', 'destination' => ' 102'])->assertStatus(202);

        $call = CallOrigination::firstOrFail();
        $this->assertSame(['101', '102'], [$call->origin, $call->destination]);
    }

    public function test_an_extension_of_another_organization_answers_like_one_that_exists_nowhere(): void
    {
        $this->extension('777', [], Organization::factory()->create());
        $token = $this->grantedToken();

        $elsewhere = $this->originate($token, ['origin' => '777', 'destination' => '102']);
        $nowhere = $this->originate($token, ['origin' => '778', 'destination' => '102']);
        $elsewhereAsDestination = $this->originate($token, ['origin' => '101', 'destination' => '777']);
        $nowhereAsDestination = $this->originate($token, ['origin' => '101', 'destination' => '778']);

        $elsewhere->assertStatus(422)->assertJsonPath('error.code', 'unknown_extension');
        $this->assertSame($elsewhere->getContent(), $nowhere->getContent());
        $elsewhereAsDestination->assertStatus(422)->assertJsonPath('error.code', 'unknown_extension');
        $this->assertSame($elsewhereAsDestination->getContent(), $nowhereAsDestination->getContent());
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_every_unusable_extension_on_either_leg_answers_one_identical_body(): void
    {
        $this->extension('201', ['status' => 'inactive']);
        $this->extension('301', ['type' => ExtensionType::QUEUE->value, 'user_id' => null]);
        $this->extension('401', ['type' => ExtensionType::FORWARD->value, 'user_id' => null]);
        $token = $this->grantedToken();

        $bodies = array_merge(
            array_map(
                fn (string $origin) => $this->refused(['origin' => $origin, 'destination' => '102'], 'unknown_extension', null, $token)->getContent(),
                ['999', '201', '301'],
            ),
            array_map(
                fn (string $destination) => $this->refused(['origin' => '101', 'destination' => $destination], 'unknown_extension', null, $token)->getContent(),
                ['999', '201', '401'],
            ),
        );

        $this->assertCount(1, array_unique($bodies));
        $this->assertStringContainsString('The origin or the destination is not a usable extension.', $bodies[0]);
    }

    /** @return array<string, array{ExtensionType}> */
    public static function nonUserTypes(): array
    {
        $cases = array_filter(ExtensionType::cases(), fn (ExtensionType $type) => $type !== ExtensionType::USER);

        return array_combine(
            array_map(fn (ExtensionType $type) => $type->value, $cases),
            array_map(fn (ExtensionType $type) => [$type], $cases),
        );
    }

    #[DataProvider('nonUserTypes')]
    public function test_a_non_user_extension_cannot_originate(ExtensionType $type): void
    {
        $this->extension('301', ['type' => $type->value, 'user_id' => null]);

        $this->refused(['origin' => '301', 'destination' => '102'], 'unknown_extension', null);
    }

    public function test_origin_equal_to_destination_is_refused_also_after_normalization(): void
    {
        $this->refused(['origin' => ' 101', 'destination' => '101'], 'same_origin_and_destination', 'destination');
        $this->refused(['origin' => '+12025550123', 'destination' => ' +12025550123 '], 'same_origin_and_destination', 'destination');
    }

    public function test_a_whitespace_padded_external_origin_still_needs_the_external_grant(): void
    {
        $this->originate($this->grantedToken(), ['origin' => "\t+12025550123", 'destination' => '101'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'external_origin_not_permitted');
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_a_non_plus_external_spelling_cannot_skip_the_grant_or_the_classifier(): void
    {
        $this->refused(['origin' => '101', 'destination' => '0012025550123x'], 'invalid_number', 'destination', $this->grantedToken());
    }

    public function test_an_external_destination_needs_no_grant_and_is_accepted_whatever_the_whitelist_says(): void
    {
        $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => ' +12025550123 '])
            ->assertStatus(202);

        $this->assertSame('destination_not_allowed', CallOrigination::firstOrFail()->outcome->value);
        $this->assertNoProviderRequest();
    }

    public function test_a_granted_external_origin_is_not_placeable_before_the_whitelist_exists(): void
    {
        $this->refused(['origin' => self::EXTERNAL, 'destination' => '101'], 'origin_not_allowed', 'origin');
    }

    public function test_an_own_did_origin_needs_the_grant_and_is_not_placeable_yet(): void
    {
        DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => self::EXTERNAL, 'status' => 'active']);

        $this->originate($this->grantedToken(), ['origin' => self::EXTERNAL, 'destination' => '101'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'external_origin_not_permitted');
        $this->refused(['origin' => self::EXTERNAL, 'destination' => '101'], 'origin_not_allowed', 'origin');
    }

    public function test_a_well_formed_number_libphonenumber_rejects_is_invalid(): void
    {
        $this->refused(['origin' => '101', 'destination' => '+15550100123'], 'invalid_number', 'destination', $this->grantedToken());
    }

    /** @return array<string, array{ExtensionType}> */
    public static function outwardDestinationTypes(): array
    {
        return [
            'forward' => [ExtensionType::FORWARD],
            'custom_logic' => [ExtensionType::CUSTOM_LOGIC],
        ];
    }

    #[DataProvider('outwardDestinationTypes')]
    public function test_an_outward_dialing_destination_type_needs_the_external_grant(ExtensionType $type): void
    {
        $this->extension('401', ['type' => $type->value, 'user_id' => null]);
        $body = ['origin' => '101', 'destination' => '401'];

        $this->refused($body, 'unknown_extension', null, $this->grantedToken());

        $this->originate($this->externalToken(), $body)->assertStatus(202);
        $this->assertSame('401', CallOrigination::firstOrFail()->destination);
    }

    public function test_look_alike_digits_are_refused_without_a_database_query(): void
    {
        $token = $this->grantedToken();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        foreach (['１０１', '١٠١'] as $value) {
            $this->originate($token, ['origin' => $value, 'destination' => '102'])
                ->assertStatus(422)->assertJsonPath('error.code', 'invalid_number')->assertJsonPath('error.details.field', 'origin');
        }

        $lookups = array_filter($queries, fn (string $sql) => str_contains($sql, 'extensions') || str_contains($sql, 'did_numbers'));
        $this->assertSame([], array_values($lookups));
        $this->assertNoProviderRequest();
    }

    public function test_an_organization_without_cloudonix_settings_is_voice_not_configured(): void
    {
        CloudonixSettings::forOrganization($this->org->id)->delete();

        $this->refused(['origin' => '101', 'destination' => '102'], 'voice_not_configured', 'origin', $this->grantedToken());
    }
}
