<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination\Support;

use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Services\ApiKeyService;
use App\Services\CallOrigination\OriginationUrlSigner;
use Illuminate\Testing\TestResponse;

/** An organization with user extensions 101 and 102 and a call origination row between them. */
trait BuildsOriginationCallbacks
{
    private const DOMAIN = 'origination.cloudonix.net';

    private const KEY = 'origination-requests-api-key-1234567890';

    private Organization $org;

    private function createOrganizationWithExtensions(): Organization
    {
        $org = Organization::factory()->create();
        CloudonixSettings::factory()->create([
            'organization_id' => $org->id,
            'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::KEY,
        ]);
        foreach (['101', '102'] as $number) {
            Extension::factory()->withUser()->create(['organization_id' => $org->id, 'extension_number' => $number]);
        }

        return $org;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{resource: string, level: string}>|null  $permissions  the key's grants; both origination grants by default
     */
    private function placingCall(?Organization $org = null, string $state = 'placing', array $attributes = [], ?array $permissions = null): CallOrigination
    {
        $org ??= $this->org;
        // The connect step re-checks the key's authority, so the row needs a live key with the grants.
        [$key] = app(ApiKeyService::class)->create(
            organizationId: $org->id,
            name: 'crm',
            permissions: $permissions ?? [['resource' => 'call-originations', 'level' => 'write'], ['resource' => 'call-originations-external', 'level' => 'write']],
            createdBy: null,
        );

        return CallOrigination::factory()->{$state}()->create($attributes + [
            'organization_id' => $org->id,
            'api_key_id' => $key->id,
            'origin' => '101',
            'destination' => '102',
        ]);
    }

    private function signer(): OriginationUrlSigner
    {
        return app(OriginationUrlSigner::class);
    }

    /** @param  array<string, mixed>  $body */
    private function postConnect(CallOrigination $call, array $body = []): TestResponse
    {
        return $this->postJson($this->signer()->connectUrl($call), $body + ['CallSid' => 'CAorig1', 'Domain' => self::DOMAIN]);
    }

    /** @param  array<string, mixed>  $body */
    private function postStatus(CallOrigination $call, array $body = []): TestResponse
    {
        return $this->postJson($this->signer()->statusUrl($call), $body);
    }
}
