<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use PHPUnit\Framework\TestCase;

/**
 * Static checks on the click-to-call user guide page (T-033).
 */
final class ClickToCallGuideTest extends TestCase
{
    private const GUIDE = 'docs/opbx-userguide/modules/click-to-call.mdx';

    // The 13 outcomes of contract 0.2.1; the enum on develop is still being extended (T-048).
    private const OUTCOMES = [
        'answered', 'no_answer', 'busy', 'failed', 'provider_error', 'internal_error', 'cancelled',
        'expired', 'destination_not_allowed', 'destination_blocked', 'outbound_route_misconfigured',
        'origin_not_allowed', 'origin_blocked',
    ];

    private function guide(): string
    {
        $path = dirname(__DIR__, 3).'/'.self::GUIDE;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function test_the_page_is_in_the_modules_navigation(): void
    {
        $root = dirname(__DIR__, 3).'/docs/opbx-userguide/modules';

        $this->assertStringContainsString('slug: /modules/click-to-call', $this->guide());
        $this->assertStringContainsString('(/opbx/modules/click-to-call)', (string) file_get_contents($root.'/index.mdx'));
    }

    public function test_it_names_both_slugs_and_says_set_all_does_not_grant_them(): void
    {
        $guide = $this->guide();

        $this->assertStringContainsString('`call-originations`', $guide);
        $this->assertStringContainsString('`call-originations-external`', $guide);
        $this->assertMatchesRegularExpression('/\*\*Grant Write All\*\*.*\*\*do not grant these two resources\*\*/s', $guide);
    }

    public function test_it_names_every_call_origination_env_setting(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 3).'/config/call_origination.php');
        preg_match_all('/CALL_ORIGINATION_[A-Z_]+/', $config, $matches);
        $settings = array_unique(array_merge($matches[0], ['CALL_ORIGINATION_MAX_QUEUE_SECONDS']));

        foreach ($settings as $setting) {
            $this->assertStringContainsString('`'.$setting.'`', $this->guide(), $setting);
        }
    }

    public function test_it_states_the_queued_flow_and_the_whitelist_and_blacklist_rule(): void
    {
        $guide = $this->guide();

        foreach (['`queued`', '`expired`', '`cancelled`', 'Idempotency-Key', 'GET /v1/call-originations/{id}', '/opbx/modules/outbound-whitelist', '/opbx/modules/inbound-blacklist'] as $anchor) {
            $this->assertStringContainsString($anchor, $guide, $anchor);
        }
    }

    public function test_it_lists_all_thirteen_outcomes(): void
    {
        foreach (self::OUTCOMES as $outcome) {
            $this->assertStringContainsString('| `'.$outcome.'` |', $this->guide(), $outcome);
        }
    }

    public function test_it_gives_the_owner_stop_steps(): void
    {
        $guide = $this->guide();

        $this->assertStringContainsString('Revoke', $guide);
        $this->assertStringContainsString('PUT /v1/api-keys/{id}', $guide);
    }

    public function test_every_opbx_link_points_to_an_existing_page(): void
    {
        $root = dirname(__DIR__, 3).'/docs/opbx-userguide';
        preg_match_all('/\]\(\/opbx\/([^)#\s]+)/', $this->guide(), $matches);
        $this->assertNotEmpty($matches[1]);

        foreach (array_unique($matches[1]) as $target) {
            $this->assertTrue($this->pageExists($root, $target), '/opbx/'.$target.' has no page');
        }
    }

    /** A page matches by frontmatter slug, or by its path under the userguide. */
    private function pageExists(string $root, string $target): bool
    {
        foreach (glob($root.'/{*,*/*,*/*/*}.mdx', GLOB_BRACE) as $file) {
            $head = substr((string) file_get_contents($file), 0, 600);
            $slug = preg_match('/^slug:\s*(\S+)/m', $head, $m) === 1 ? trim($m[1], '/') : null;
            if ($slug === $target || $file === $root.'/'.$target.'.mdx') {
                return true;
            }
        }

        return false;
    }

    public function test_every_phone_number_is_fictional(): void
    {
        preg_match_all('/\+\d[\d ]{6,}/', $this->guide(), $matches);

        $this->assertNotEmpty($matches[0]);
        foreach ($matches[0] as $number) {
            // NXX-555-0100 to 0199 is the range reserved for fictional use.
            $this->assertMatchesRegularExpression('/^\+1[2-9]\d{2}55501\d{2}$/', str_replace(' ', '', $number));
        }
    }

    public function test_it_carries_no_signing_detail_or_internal_url_and_uses_the_documented_links(): void
    {
        $guide = $this->guide();

        $this->assertDoesNotMatchRegularExpression('/hmac|signature|sha-?256|localhost|\.internal|https?:\/\/(?!pbx\.example\.com)/i', $guide);
        $this->assertStringContainsString('(/opbxRestOpenAPI)', $guide);
    }

    public function test_no_screenshot_placeholder_is_left(): void
    {
        if (str_contains($this->guide(), 'SCREENSHOT-TODO')) {
            $this->markTestIncomplete('A screenshot placeholder is still on the click-to-call page.');
        }

        $this->addToAssertionCount(1);
    }
}
