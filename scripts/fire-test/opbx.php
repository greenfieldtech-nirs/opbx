<?php

declare(strict_types=1);

/**
 * The OPBX side of the fire test: makes and removes the test records, and reads what OPBX recorded.
 * Used by run.py. Runs in the app container: docker exec opbx_app php scripts/fire-test/opbx.php COMMAND
 *
 * Commands: setup | cleanup | agent QUEUE PHONE STATE | set NAME VALUE | log SINCE_UTC | hangup |
 *           post PHONE|owner PATH JSON | api PHONE|owner METHOD PATH | mailto ADDRESS | email-provider | email ID |
 *           campaign RING_GROUP VOICEMAIL_DETECTION(0|1) | campaign-result | leftover SINCE_UTC
 */

use App\Models\AutoDialerCampaign;
use App\Models\AutoDialerList;
use App\Models\CallQueue;
use App\Models\CallQueueAgent;
use App\Models\CloudonixSettings;
use App\Models\ConferenceRoom;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\IvrMenuOption;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Models\User;
use App\Scopes\OrganizationScope;
use App\Services\ActiveCallsService;
use App\Services\CallQueue\QueueAgentStateService;
use App\Services\Email\Validation\ProviderConfigurationValidator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($app->environment('production')) {
    exit("The fire test never runs on production.\n");
}

/** The phones that get a temporary user during a run, and the role of that user. */
const PHONE_ROLES = ['1004' => 'pbx_user', '1005' => 'pbx_user', '1008' => 'supervisor', '1009' => 'pbx_user'];
/** A voicemail switch left on would change what a missed call does, so a run starts with all of them off. */
const VOICEMAIL_PHONES = ['1004', '1005', '1008', '1009', '2001'];
const RESTORE_FILE = __DIR__.'/../../storage/app/fire-test-restore.json';

[, $command, $a, $b, $c] = $argv + [null, '', '', '', ''];
$org = (int) CloudonixSettings::withoutGlobalScopes()->where('domain_name', getenv('SIP_DOMAIN'))->value('organization_id');
if ($org === 0) {
    exit("No organization uses the domain in .env.sip-phones.\n");
}

$extensionId = fn (string $number): int => (int) DB::table('extensions')
    ->where(['organization_id' => $org, 'extension_number' => $number])->value('id');

/** The owner's settings a run may change. The first change saves the old values; cleanup puts them back. */
$settings = fn (): array => [
    'recording' => CloudonixSettings::withoutGlobalScopes()->where('organization_id', $org)->value('call_recording_mode'),
] + collect(VOICEMAIL_PHONES)->mapWithKeys(fn ($phone) => [
    "voicemail_$phone" => DB::table('extensions')->where('id', $extensionId($phone))->value('voicemail_enabled'),
])->all() + collect(PHONE_ROLES)->mapWithKeys(fn ($role, $phone) => [
    "user_$phone" => DB::table('extensions')->where('id', $extensionId((string) $phone))->value('user_id'),
])->all();
$change = function (string $name, mixed $value) use ($org, $extensionId): void {
    match ($name) {
        'recording' => CloudonixSettings::withoutGlobalScopes()->where('organization_id', $org)->first()->update(['call_recording_mode' => $value]),
        default => Extension::findOrFail($extensionId(substr(strrchr($name, '_'), 1)))
            ->forceFill(str_starts_with($name, 'voicemail_') ? ['voicemail_enabled' => $value] : ['user_id' => $value ?: null])->save(),
    };
};

$cleanup = function () use ($org, $change): void {
    // Linking a temporary user gives it the mailbox's unassigned messages: take them back before it is deleted.
    DB::table('voicemail_messages')->where('organization_id', $org)
        ->whereIn('left_for_user_id', User::where('organization_id', $org)->where('name', 'like', 'FIRE %')->pluck('id'))
        ->update(['left_for_user_id' => null]);
    if (is_file(RESTORE_FILE)) {
        foreach (json_decode(file_get_contents(RESTORE_FILE), true) as $name => $value) {
            $change($name, $value);
        }
    }
    $ours = fn (string $model) => $model::where('organization_id', $org)->where('name', 'like', 'FIRE %')->get();
    Extension::where('organization_id', $org)->whereBetween('extension_number', ['9100', '9149'])->get()->each->delete();
    foreach ($ours(IvrMenu::class) as $menu) {
        IvrMenuOption::where('ivr_menu_id', $menu->id)->delete();
        $menu->delete();
    }
    foreach ($ours(RingGroup::class) as $group) {
        RingGroupMember::where('ring_group_id', $group->id)->delete();
        $group->delete();
    }
    foreach ($ours(CallQueue::class) as $queue) {
        CallQueueAgent::where('call_queue_id', $queue->id)->pluck('user_id')
            ->each(fn ($user) => app(QueueAgentStateService::class)->setState($queue, $user, 'logged_out'));
        CallQueueAgent::where('call_queue_id', $queue->id)->delete();
        $queue->delete();
    }
    $ours(ConferenceRoom::class)->each->delete();
    $ours(AutoDialerList::class)->each->delete();
    $ours(AutoDialerCampaign::class)->each->delete();
    $ours(User::class)->each->delete();
    @unlink(RESTORE_FILE);
};

$setup = function () use ($org, $extensionId, $settings, $change, $cleanup): void {
    $cleanup();
    if (DB::table('extensions')->where('organization_id', $org)->whereBetween('extension_number', ['9100', '9149'])->exists()) {
        exit("Extensions 9100 to 9149 are in use.\n");
    }
    file_put_contents(RESTORE_FILE, json_encode($settings()));
    foreach (VOICEMAIL_PHONES as $phone) {
        $change("voicemail_$phone", false);
    }

    $phone4 = $extensionId('1004');
    $phone5 = $extensionId('1005');
    $outside = getenv('FIRE_OUTSIDE');
    $music = DB::table('recordings')->where(['organization_id' => $org, 'status' => 'active'])->value('id');

    $ext = function (string $number, string $type, array $configuration, string $status = 'active') use ($org): int {
        $extension = new Extension;
        $extension->forceFill(['organization_id' => $org, 'extension_number' => $number, 'type' => $type, 'status' => $status,
            'voicemail_enabled' => false, 'configuration' => $configuration])->save();

        return $extension->id;
    };
    $group = function (string $number, string $name, string $strategy, array $members, array $fallback = ['fallback_action' => 'hangup']) use ($org, $ext): int {
        $group = RingGroup::create(['organization_id' => $org, 'name' => "FIRE $name", 'strategy' => $strategy, 'timeout' => 10,
            'ring_turns' => 1, 'status' => 'active'] + $fallback);
        foreach ($members as $i => $member) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member, 'priority' => $i + 1]);
        }
        $ext($number, 'ring_group', ['ring_group_id' => $group->id]);

        return $group->id;
    };
    $menu = function (string $number, string $name, array $options, array $prompt) use ($org, $ext, $phone5): int {
        $menu = IvrMenu::create(['organization_id' => $org, 'name' => "FIRE $name", 'max_timeout' => 5, 'inter_digit_timeout' => 2,
            'max_turns' => 2, 'failover_destination_type' => 'extension', 'failover_destination_id' => $phone5, 'status' => 'active'] + $prompt);
        foreach ($options as $digit => [$type, $id]) {
            IvrMenuOption::create(['ivr_menu_id' => $menu->id, 'input_digits' => (string) $digit, 'destination_type' => $type,
                'destination_id' => $id, 'priority' => $digit]);
        }
        $ext($number, 'ivr', ['ivr_id' => $menu->id]);

        return $menu->id;
    };

    $ext('9101', 'forward', ['forward_to' => '1005']);
    $toOutside = $ext('9102', 'forward', ['forward_to' => $outside]);
    $ext('9109', 'forward', ['forward_to' => '1005'], 'inactive');

    $group('9111', 'all phones', 'simultaneous', [$phone4, $phone5]);
    $toPhone5 = $group('9112', 'only 1005', 'simultaneous', [$phone5]);
    $group('9113', '1005 then 1004', 'sequential', [$phone5, $phone4]);
    $group('9114', 'round robin', 'round_robin', [$phone5, $phone4]);
    $group('9115', '1005 else 1004', 'simultaneous', [$phone5], ['fallback_action' => 'extension', 'fallback_extension_id' => $phone4]);

    $second = $menu('9122', 'second menu', [1 => ['extension', $phone5]], ['tts_text' => 'This is the second menu. Press one.']);
    $menu('9121', 'menu', [1 => ['extension', $phone5], 2 => ['ring_group', $toPhone5], 3 => ['extension', $toOutside], 4 => ['ivr_menu', $second]],
        ['tts_text' => 'This is the fire test menu. Press one for extension ten oh five, two for the group, three for the outside number, four for the second menu.']);
    $menu('9123', 'recorded menu', [1 => ['extension', $phone5]], ['recording_id' => $music]);

    // Queue agents, supervisors and people who transfer calls are users, so the phones get a temporary user for the length of the run.
    $agent = [];
    foreach (PHONE_ROLES as $phone => $role) {
        $agent[$phone] = User::forceCreate(['organization_id' => $org, 'name' => "FIRE user $phone", 'email' => "fire-user-$phone@example.test",
            'role' => $role, 'status' => 'active'])->id;
        $change("user_$phone", $agent[$phone]);
    }
    $queue = function (string $number, string $name, array $options = [], array $phones = ['1005']) use ($org, $ext, $agent): void {
        $queue = CallQueue::create($options + ['organization_id' => $org, 'name' => "FIRE $name", 'strategy' => 'round_robin', 'agent_ring_timeout' => 10,
            'max_wait_seconds' => 90, 'wrap_up_seconds' => 0, 'announce_position' => false, 'immediate_connect' => false,
            'conference_ring_all' => false, 'fallback_action' => 'hangup', 'status' => 'active']);
        foreach ($phones as $phone) {
            CallQueueAgent::create(['organization_id' => $org, 'call_queue_id' => $queue->id, 'user_id' => $agent[$phone]]);
        }
        $ext($number, 'queue', ['call_queue_id' => $queue->id]);
    };
    $queue('9131', 'queue');
    $queue('9132', 'short wait', ['max_wait_seconds' => 15, 'fallback_action' => 'extension', 'fallback_extension_id' => $phone4]);
    $queue('9133', 'wrap-up', ['wrap_up_seconds' => 20]);
    $queue('9134', 'place in line', ['announce_position' => true, 'moh_recording_id' => $music]);
    $queue('9135', 'ring all', ['strategy' => 'ring_all'], ['1004', '1005']);
    $queue('9136', 'least talk time', ['strategy' => 'least_talk_time'], ['1004', '1005']);
    $queue('9137', 'fewest calls', ['strategy' => 'fewest_calls'], ['1004', '1005']);
    $queue('9138', 'round robin', [], ['1004', '1005']);

    $room = function (string $number, string $name, array $options) use ($org, $ext): void {
        $room = ConferenceRoom::create($options + ['organization_id' => $org, 'name' => "FIRE $name", 'max_participants' => 5, 'status' => 'active',
            'pin_required' => false, 'recording_enabled' => false, 'recording_auto_start' => false, 'wait_for_host' => false,
            'mute_on_entry' => false, 'announce_join_leave' => false, 'music_on_hold' => false, 'talk_detection_enabled' => false]);
        $ext($number, 'conference', ['conference_room_id' => $room->id]);
    };
    $room('9141', 'room', []);
    $room('9142', 'room with PIN', ['pin_required' => true, 'pin' => '4321']);
    $room('9143', 'room with host', ['wait_for_host' => true, 'host_pin' => '9876', 'music_on_hold' => true]);
    $room('9145', 'room for two', ['max_participants' => 2]);
    $room('9144', 'muted room', ['mute_on_entry' => true, 'announce_join_leave' => true, 'host_pin' => '9876', 'wait_for_host' => true]);
};

/** Calls the OPBX API as the owner, or as the user of a phone. */
$as = function (string $who, string $method, string $uri, string $body = '') use ($app, $org, $settings): Response {
    $users = User::withoutGlobalScopes()->where('organization_id', $org);
    Sanctum::actingAs($who === 'owner' ? $users->where('role', 'owner')->first() : $users->findOrFail($settings()["user_$who"]), ['*']);

    return $app->make(Illuminate\Contracts\Http\Kernel::class)->handle(Request::create($uri, $method,
        server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $body));
};

/** Starts an auto dialer campaign that calls the outside number once and connects it to a ring group. */
$campaign = function (string $group, bool $detectVoicemail) use ($as, $org): int {
    $api = function (string $method, string $path, array $body = []) use ($as): array {
        $response = $as('owner', $method, "/api/v1/auto-dialer-campaigns$path", json_encode($body));
        if ($response->getStatusCode() >= 300) {
            exit("$method $path: ".$response->getContent()."\n");
        }

        return $response->getData(true)['data'] ?? [];
    };
    $list = $api('POST', '/lists', ['name' => 'FIRE list'])['id'];
    $api('POST', "/lists/$list/destinations", ['phone_number' => '+'.getenv('FIRE_OUTSIDE')]);
    $allDay = ['enabled' => true, 'time_ranges' => [['id' => 'all', 'start_time' => '00:00', 'end_time' => '23:59']]];
    $action = $detectVoicemail ? 'CONTINUE' : null;
    $campaign = $api('POST', '', [
        'name' => 'FIRE campaign', 'routing_destination_type' => 'ring_group',
        'routing_destination_id' => RingGroup::where(['organization_id' => $org, 'name' => "FIRE $group"])->value('id'),
        'caller_id' => '+'.ltrim(DB::table('did_numbers')->where(['organization_id' => $org, 'status' => 'active'])->value('phone_number'), '+'),
        'dial_timeout' => 40, 'destination_connect' => 'connected', 'max_dial_attempts' => 1, 'concurrent_active_calls' => 1,
        'schedule' => array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], $allDay),
        'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(), 'timezone' => 'UTC',
        'action_voicemail' => $action, 'action_unknown' => $action,
    ])['id'];
    $api('POST', "/lists/$list/assign", ['campaign_id' => $campaign]);
    $api('PATCH', "/$campaign/start");

    return $campaign;
};

$result = OrganizationScope::bypass(fn () => match ($command) {
    'setup' => DB::transaction($setup),
    'cleanup' => DB::transaction($cleanup),
    'agent' => app(QueueAgentStateService::class)->setState(
        CallQueue::where(['organization_id' => $org, 'name' => "FIRE $a"])->firstOrFail(), (int) $settings()["user_$b"], $c),
    // Answers with the value from before, to put it back.
    'set' => [$settings()[$a] ?? null, $change($a, $b)][0],
    'log' => [
        'calls' => DB::table('call_detail_records')->where('organization_id', $org)->where('session_timestamp', '>=', $a)->orderBy('id')
            ->get(['from', 'to', 'direction', 'disposition', 'billsec', 'extension_number', 'recording_status', 'recording_stored_path', 'went_to_voicemail']),
        'queue' => DB::table('queue_calls')->where('organization_id', $org)->where('entered_at', '>=', $a)->orderBy('id')
            ->get(['from_number', 'disposition', 'waiting_seconds', 'answered_at']),
        'live' => app(ActiveCallsService::class)->forOrganization($org, null)->count(),
        'sessions' => app(ActiveCallsService::class)->forOrganization($org, null)->pluck('session_id'),
    ],
    'post' => [
        'status' => ($response = $as($a, 'POST', $b, $c))->getStatusCode(),
        'body' => $response->getData(true),
    ],
    // The body in base64: it may be the audio of a voicemail message.
    'api' => (function () use ($as, $a, $b, $c): array {
        $response = $as($a, $b, $c);
        ob_start();
        $response->sendContent();

        return ['status' => $response->getStatusCode(), 'body' => base64_encode((string) ob_get_clean())];
    })(),
    // Only the temporary user of this run gets another address; cleanup deletes that user.
    'mailto' => User::where(['organization_id' => $org, 'name' => 'FIRE user 1005'])->firstOrFail()->forceFill(['email' => $a])->save(),
    'email-provider' => app(ProviderConfigurationValidator::class)->validate()->getProvider(),
    'email' => DB::table('voicemail_messages')->where(['organization_id' => $org, 'id' => $a])->first(['email_attempts', 'email_settled_at']),
    'campaign' => $campaign($a, (bool) $b),
    'campaign-result' => [
        'status' => DB::table('auto_dialer_campaigns')->where(['organization_id' => $org, 'name' => 'FIRE campaign'])->latest('id')->value('status'),
        'calls' => DB::table('auto_dialer_call_sessions')->where('organization_id', $org)->where('created_at', '>=', $a)
            ->get(['status', 'disposition', 'amd_result', 'billsec']),
    ],
    'hangup' => app(ActiveCallsService::class)->forOrganization($org, null)
        ->map(fn ($call) => $as('owner', 'DELETE', "/api/v1/session-updates/{$call->session_id}/disconnect")->getStatusCode()),
    'leftover' => [
        'live' => app(ActiveCallsService::class)->forOrganization($org, null)->count(),
        'waiting' => DB::table('queue_calls')->where('organization_id', $org)->where('entered_at', '>=', $a)->whereNull('disposition')->count(),
        'failed_jobs' => DB::table('failed_jobs')->where('failed_at', '>=', $a)->count(),
    ],
    default => exit("Unknown command.\n"),
});

echo json_encode($result), "\n";
