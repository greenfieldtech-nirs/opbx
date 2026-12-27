<?php

declare(strict_types=1);

namespace Tests\Feature\Embed;

use App\Enums\UserRole;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserEmbedToken;
use App\Scopes\OrganizationScope;
use App\Services\EmbedTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The embed widget completes an attended transfer through the same path as the Web Phone, behind the
 * snippet's "Allow call transfer" switch.
 */
final class EmbedAttendedTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organization::factory()->create();
        $this->user = User::factory()->create(['organization_id' => $org->id, 'role' => UserRole::PBX_USER]);
        Extension::factory()->create(['organization_id' => $org->id, 'user_id' => $this->user->id, 'type' => 'user', 'extension_number' => '1001', 'status' => 'active']);
        CloudonixSettings::factory()->create(['organization_id' => $org->id, 'domain_name' => 'acme.cx', 'embed_allowed_domains' => ['crm.acme.com']]);

        [, $this->token] = app(EmbedTokenService::class)->generateFor($this->user);
    }

    private function complete(array $headers = ['Origin' => 'https://crm.acme.com'])
    {
        return $this->withHeaders(['Authorization' => "Bearer {$this->token}"] + $headers)
            ->postJson('/api/v1/embed/transfer/attended', ['call_id' => 'x@pbx', 'consult_call_id' => 'y@pbx']);
    }

    public function test_attended_transfer_follows_the_snippets_transfer_switch(): void
    {
        $this->complete()->assertForbidden();

        OrganizationScope::bypass(fn () => UserEmbedToken::where('user_id', $this->user->id)->update(['allow_transfer' => true]));

        // Reaches the shared path: no such call for this extension.
        $this->complete()->assertNotFound();
        // A bare token without a browser origin is refused.
        $this->flushHeaders()->complete([])->assertForbidden();
    }
}
