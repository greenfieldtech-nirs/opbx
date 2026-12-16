<?php

declare(strict_types=1);

use App\Models\AiAssistantLoadBalancer;
use App\Models\CloudonixSettings;
use App\Services\ApiKeyService;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\VoiceRouting\AlbsDistributionService;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\NullHandler;

// Fire test: the "Check" tests of docs/testing/fire-test/PLAN.md (no calls, no real traffic).
// Run:  docker exec opbx_app php /var/www/html/scripts/fire-test/checks.php [ID ...]
// Every test runs in its own database transaction that is always rolled back. stdout holds only JSON lines.
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

ini_set('display_errors', 'stderr');

// ---- Keep every side effect inside this process ----
$nullLog = ['driver' => 'monolog', 'handler' => NullHandler::class];
config(['cache.default' => 'array', 'queue.default' => 'null', 'broadcasting.default' => 'null', 'logging.default' => 'null',
    'database.redis.options.prefix' => 'firetest:', 'logging.channels' => ['null' => $nullLog]]);
foreach (array_keys(config('logging.channels')) as $channel) {
    config(["logging.channels.$channel" => $nullLog]);
}
foreach (['redis', 'log'] as $name) { // rebuilt from the config above
    $app->forgetInstance($name);
    Facade::clearResolvedInstance($name);
}
Queue::fake();
Mail::fake();
Http::preventStrayRequests();
Http::fake(['*/queue/poll*' => Http::response(['action' => 'overflow']), '*' => Http::response([], 200)]);

const ORG = 2;
$settings = CloudonixSettings::withoutGlobalScopes()->where('organization_id', ORG)->first();
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$sid = 0;
$next = 9149; // extension numbers 9150-9199, handed out again for every test

// ---- Small helpers ----

/** Insert a row (organization, timestamps and JSON added for you); returns its id. */
function row(string $table, array $v): int
{
    static $cols = [];
    $cols[$table] ??= Schema::getColumnListing($table);
    if (isset($v['name'])) {
        $v['name'] .= ' '.++$GLOBALS['n'];
    } // names are unique per organization
    if (in_array('organization_id', $cols[$table])) {
        $v += ['organization_id' => ORG];
    }
    foreach (['created_at', 'updated_at'] as $c) {
        if (in_array($c, $cols[$table])) {
            $v += [$c => now()];
        }
    }

    return DB::table($table)->insertGetId(array_map(fn ($x) => is_array($x) ? json_encode($x) : $x, $v));
}

/** Send a request to OPBX through the real HTTP stack. Returns the body; $GLOBALS['status'] holds the status. */
function send(string $path, array $body, array $headers = [], ?string $token = null): string
{
    global $http, $settings;
    $headers += ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $settings->domain_requests_api_key)];
    $headers = array_filter($headers);
    $body += ['Domain' => $settings->domain_name];
    ob_start();
    $res = $http->handle(Request::create($path, 'POST', [], [], [], $headers, json_encode($body)));
    ob_end_clean();
    $GLOBALS['status'] = $res->getStatusCode();

    return $res->getContent();
}

/** Cloudonix asks OPBX where a call goes; the answer is CXML. */
function call(string $to, string $from, string $direction = 'subscriber', ?string $sid = null, array $more = []): string
{
    global $settings;
    $sid ??= 'fire-'.++$GLOBALS['sid'];

    return send('/api/voice/route', ['CallSid' => $sid, 'From' => $from, 'To' => $to, 'Domain' => $settings->domain_name, 'Direction' => $direction, 'CallStatus' => 'ringing'] + $more);
}

/** The caller presses a key in a menu (an empty string = presses nothing). */
function pressKey(int $menu, string $sid, string $digits): string
{
    global $settings;

    return send("/api/voice/ivr-input?menu_id=$menu", ['CallSid' => $sid, 'Digits' => $digits, 'From' => '1004', 'To' => '9150', 'Domain' => $settings->domain_name, 'CallStatus' => 'in-progress']);
}

/** Same call from outside to one of our numbers. */
function incoming(string $did, string $from = '+15550109999'): string
{
    return call($did, $from, 'inbound');
}

/** The answer with the per-call ids removed, so two answers for the same place compare equal. */
function shape(string $xml, bool $withoutSpeech = false): string
{
    $xml = preg_replace('/fire-\d+|fire-ref/', 'SID', $xml);
    if ($withoutSpeech) {
        $xml = preg_replace('~<Say.*?</Say>~s', '', $xml);
    }

    return preg_replace('/\s+/', ' ', trim($xml));
}

function dials(string $xml): bool
{
    return str_contains($xml, '<Dial');
}
function says(string $xml): bool
{
    return str_contains($xml, '<Say');
}
function hangsUp(string $xml): bool
{
    return str_contains($xml, '<Hangup');
}
function ends(string $xml): bool
{
    return ! dials($xml) && ! str_contains($xml, '<Gather') && ! str_contains($xml, '<Redirect');
}

function ext(string $type = 'user', array $config = [], string $status = 'active', array $more = []): int
{
    return row('extensions', ['extension_number' => (string) ++$GLOBALS['next'], 'type' => $type, 'status' => $status,
        'voicemail_enabled' => 0, 'configuration' => $config] + $more);
}
function extId(string $number): int
{
    return (int) DB::table('extensions')->where('organization_id', ORG)->where('extension_number', $number)->value('id');
}
function extNumber(int $id): string
{
    return (string) DB::table('extensions')->where('id', $id)->value('extension_number');
}

function did(string $type, array $config = [], string $status = 'active'): string
{
    $number = '+155501000'.str_pad((string) ++$GLOBALS['didCount'], 2, '0', STR_PAD_LEFT);
    row('did_numbers', ['phone_number' => $number, 'friendly_name' => 'FIRE number', 'routing_type' => $type, 'routing_config' => $config, 'status' => $status]);

    return $number;
}

function ringGroup(string $strategy = 'simultaneous', array $fallback = ['fallback_action' => 'hangup'], string $status = 'active'): int
{
    $id = row('ring_groups', ['name' => 'FIRE group', 'strategy' => $strategy, 'timeout' => 20, 'ring_turns' => 1, 'status' => $status] + $fallback);
    row('ring_group_members', ['ring_group_id' => $id, 'extension_id' => extId('1005'), 'priority' => 1]);

    return $id;
}
function ivr(string $failover = 'hangup', ?int $failoverId = null, array $options = [], string $status = 'active'): int
{
    $id = row('ivr_menus', ['name' => 'FIRE menu', 'tts_text' => 'FIRE menu', 'max_timeout' => 5, 'inter_digit_timeout' => 2, 'max_turns' => 2,
        'failover_destination_type' => $failover, 'failover_destination_id' => $failoverId, 'status' => $status]);
    foreach ($options as $digits => [$type, $target]) {
        row('ivr_menu_options', ['ivr_menu_id' => $id, 'input_digits' => (string) $digits, 'destination_type' => $type, 'destination_id' => $target, 'priority' => 1]);
    }

    return $id;
}
function queue(array $fallback = ['fallback_action' => 'hangup'], string $status = 'active'): int
{
    return row('call_queues', ['name' => 'FIRE queue', 'strategy' => 'ring_all', 'agent_ring_timeout' => 20, 'max_wait_seconds' => 15, 'wrap_up_seconds' => 0,
        'announce_position' => 0, 'announce_position_timeout' => 30, 'immediate_connect' => 0, 'conference_ring_all' => 0, 'status' => $status] + $fallback);
}
function room(): int
{
    return row('conference_rooms', ['name' => 'FIRE room', 'max_participants' => 10, 'status' => 'active', 'pin_required' => 0, 'recording_enabled' => 0,
        'recording_auto_start' => 0, 'wait_for_host' => 0, 'mute_on_entry' => 0, 'announce_join_leave' => 0, 'music_on_hold' => 1, 'talk_detection_enabled' => 0]);
}
function assistant(string $status = 'active'): int
{
    return row('ai_assistants', ['name' => 'FIRE assistant', 'status' => $status, 'provider' => 'dummy', 'protocol' => 'dummy', 'configuration' => []]);
}
function balancer(string $strategy = 'round_robin', array $members = [], array $fallback = ['fallback_action' => 'hangup']): int
{
    $id = row('ai_assistant_load_balancers', ['name' => 'FIRE balancer', 'strategy' => $strategy, 'follow_through' => 0, 'status' => 'active'] + $fallback);
    foreach ($members as $i => [$assistantId, $weight]) {
        row('ai_assistant_load_balancer_members', ['load_balancer_id' => $id, 'ai_assistant_id' => $assistantId, 'priority' => $i + 1, 'weight' => $weight, 'position' => $i + 1, 'status' => 'active']);
    }

    return $id;
}
/** Business hours: open on all 7 days within $ranges (in $zone); open and closed actions are [type, id] pairs. */
function hours(array $open, array $closed, array $ranges = [['00:00:00', '23:59:59']], string $zone = 'UTC'): int
{
    $prefix = ['extension' => 'ext', 'ring_group' => 'rg', 'conference_room' => 'conf', 'ivr_menu' => 'ivr', 'ai_assistant' => 'ai', 'ai_load_balancer' => 'albs', 'call_queue' => 'queue', 'unavailable' => 'x'];
    $action = fn ($a) => ['target_id' => $prefix[$a[0]].'-'.$a[1]];
    $id = row('business_hours_schedules', ['name' => 'FIRE hours', 'status' => 'active', 'timezone' => $zone,
        'open_hours_action' => $action($open), 'open_hours_action_type' => $open[0], 'closed_hours_action' => $action($closed), 'closed_hours_action_type' => $closed[0]]);
    foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
        $dayId = row('business_hours_schedule_days', ['business_hours_schedule_id' => $id, 'day_of_week' => $day, 'enabled' => 1]);
        foreach ($ranges as [$from, $to]) {
            row('business_hours_time_ranges', ['business_hours_schedule_day_id' => $dayId, 'start_time' => $from, 'end_time' => $to]);
        }
    }

    return $id;
}
function rule(string $country, ?string $prefix, string $trunk, string $status = 'active', array $more = []): int
{
    return row('outbound_whitelists', ['name' => 'FIRE rule '.$country.$prefix, 'destination_country' => $country, 'destination_prefix' => $prefix,
        'outbound_trunk_name' => $trunk, 'status' => $status] + $more);
}
function block(string $type, string $pattern, string $how = 'drop', string $status = 'active', bool $global = true): int
{
    return row('inbound_blacklists', ['match_type' => $type, 'caller_id_pattern' => $pattern, 'rejection_strategy' => $how, 'torment_music_timeout' => 30,
        'is_global' => $global ? 1 : 0, 'status' => $status, 'blocked_count' => 0]);
}

/**
 * One place a call can be sent to, for every type. Returns type => [id, the answer OPBX gives when that place is called directly].
 * "Called directly" = an extension of that type is dialed, so it is the reference for "went to the right place".
 */
function places(): array
{
    $viaExtension = fn (string $type, array $config, array $more = []) => shape(call(extNumber(ext($type, $config, 'active', $more)), '1004', 'subscriber', 'fire-ref'));
    $p = ['extension' => [extId('1004'), shape(call('1004', '1005', 'subscriber', 'fire-ref'))]];
    $id = ringGroup();
    $p['ring_group'] = [$id, $viaExtension('ring_group', ['ring_group_id' => $id])];
    $id = ivr();
    $p['ivr_menu'] = [$id, $viaExtension('ivr', ['ivr_menu_id' => $id])];
    $id = queue();
    $p['call_queue'] = [$id, $viaExtension('queue', ['call_queue_id' => $id])];
    $id = room();
    $p['conference_room'] = [$id, $viaExtension('conference', ['conference_room_id' => $id])];
    $id = assistant();
    $p['ai_assistant'] = [$id, $viaExtension('ai_assistant', [], ['ai_assistant_id' => $id])];
    $id = balancer('round_robin', [[assistant(), 1]]);
    $p['ai_load_balancer'] = [$id, $viaExtension('ai_load_balancer', ['ai_load_balancer_id' => $id])];
    $p['business_hours'] = [hours(['extension', extId('1004')], ['extension', extId('1005')]), $p['extension'][1]];
    $p['unavailable'] = [0, shape(CxmlBuilderUnavailable())];
    $p['hangup'] = [0, ''];

    return $p;
}
function CxmlBuilderUnavailable(): string
{
    return CxmlBuilder::destinationUnavailable();
}

/** Is $xml the right answer for "go to $type"? Returns '' when right, else the reason. */
function wrongPlace(string $type, string $xml, array $places, bool $withoutSpeech = false): string
{
    if ($type === 'hangup') {
        return ends($xml) && hangsUp($xml) ? '' : 'did not hang up';
    }

    return shape($xml, $withoutSpeech) === shape($places[$type][1], $withoutSpeech) ? '' : 'went somewhere else: '.substr(shape($xml), 0, 140);
}

/** PASS when $bad is empty. $good says what was checked. */
function verdict(array $bad, string $good): array
{
    return $bad ? ['FAIL', implode('; ', $bad)] : ['PASS', $good];
}
function setTime(string $at, string $zone = 'UTC'): void
{
    Carbon::setTestNow(Carbon::parse("2026-12-16 $at", $zone));
}

/** Types a ring group, queue and (partly) a menu can fall back to. */
const FALLBACKS = ['extension', 'ring_group', 'ivr_menu', 'ai_assistant', 'ai_load_balancer', 'call_queue', 'hangup', 'unavailable'];
function fallbackColumns(string $type, array $places): array
{
    return ['fallback_action' => $type] + (in_array($type, ['hangup', 'unavailable']) ? [] : ["fallback_{$type}_id" => $places[$type][0]]);
}

// ---- The tests ----
$tests = [];

// B. Outgoing calls. 1004 and 9150 are our own extensions; +44 7700 900xxx is a made-up UK number.
$tests['B2'] = function () {
    $xml = call('+447700900123', '1004');

    return verdict(dials($xml) || ! says($xml) ? ['the call was not refused: '.shape($xml)] : [], 'refused with a spoken message, nothing dialed');
};
$tests['B3'] = function () {
    $bad = [];
    rule('44', null, '');                           // active rule without a trunk
    rule('49', null, 'fire-trunk', 'inactive');     // inactive rule
    foreach (['+447700900123' => 'rule without a trunk', '+4915112345678' => 'inactive rule'] as $number => $what) {
        $xml = call($number, '1004');
        if (dials($xml) || ! says($xml)) {
            $bad[] = "$what: the call was not refused";
        }
    }

    return verdict($bad, '2 of 2 refused (no trunk, inactive)');
};
$tests['B4'] = function () {
    rule('44', null, 'fire-short');
    rule('44', '7700', 'fire-long');
    $bad = [];
    if (! str_contains(call('+447700900123', '1004'), 'fire-long')) {
        $bad[] = 'the longer prefix did not win';
    }
    if (! str_contains(call('+447911123456', '1004'), 'fire-short')) {
        $bad[] = 'a number outside the long prefix did not use the country rule';
    }

    return verdict($bad, 'longer prefix wins, other numbers use the country rule');
};
$tests['B5'] = function () {
    $from = extNumber(ext());
    $dids = ['extension' => '+15550109001', 'rule' => '+15550109002', 'default' => '+15550109003'];
    $id = [];
    foreach ($dids as $k => $number) {
        $id[$k] = row('did_numbers', ['phone_number' => $number, 'routing_type' => 'unavailable', 'status' => 'active']);
    }
    $rule = rule('44', null, 'fire-trunk', 'active', ['default_caller_id_did_id' => $id['rule']]);
    DB::table('extensions')->where('extension_number', $from)->where('organization_id', ORG)->update(['default_caller_id_did_id' => $id['extension']]);
    $setDefault = fn ($didId) => DB::table('organizations')->where('id', ORG)->update(['settings' => json_encode(['default_outbound_caller_id_did_id' => $didId])]);
    $setDefault($id['default']);
    $bad = [];
    $expect = fn (string $want, string $step) => str_contains(call('+447700900123', $from), $want) ?: $bad[] = "$step: expected $want";
    $expect($dids['extension'], 'extension number set');
    DB::table('extensions')->where('extension_number', $from)->where('organization_id', ORG)->update(['default_caller_id_did_id' => null]);
    $expect($dids['rule'], 'extension removed, rule number');
    DB::table('outbound_whitelists')->where('id', $rule)->update(['default_caller_id_did_id' => null]);
    $expect($dids['default'], 'rule removed, default number');
    $setDefault(null);
    $expect('Unknown', 'all removed');

    return verdict($bad, 'extension, then rule, then default, then Unknown');
};

// C. Incoming calls
$tests['C2'] = function () {
    $p = places();
    $bad = [];
    $routes = ['extension' => ['extension_id' => extId('1004')], 'ring_group' => ['ring_group_id' => $p['ring_group'][0]], 'ivr_menu' => ['ivr_menu_id' => $p['ivr_menu'][0]],
        'call_queue' => ['call_queue_id' => $p['call_queue'][0]], 'conference_room' => ['conference_room_id' => $p['conference_room'][0]],
        'business_hours' => ['business_hours_schedule_id' => $p['business_hours'][0]], 'ai_assistant' => ['ai_assistant_id' => $p['ai_assistant'][0]],
        'ai_load_balancer' => ['ai_load_balancer_id' => $p['ai_load_balancer'][0]], 'unavailable' => []];
    foreach ($routes as $type => $config) {
        if ($reason = wrongPlace($type, incoming(did($type, $config)), $p)) {
            $bad[] = "$type: $reason";
        }
    }

    return verdict($bad, '9 of 9 went to the right place');
};
$tests['C3'] = function () {
    $bad = [];
    foreach (['not one of ours' => '+15550108000', 'inactive' => did('unavailable', [], 'inactive')] as $what => $number) {
        $xml = incoming($number);
        if (dials($xml) || ! ends($xml)) {
            $bad[] = "$what number: the call was not ended";
        }
    }

    return verdict($bad, 'unknown and inactive numbers end the call, nothing dialed');
};
$tests['C4'] = function () {
    $xml = incoming(did('extension', ['extension_id' => extId('1004')]), 'anonymous');

    return verdict(str_contains($xml, '<Number>1004</Number>') ? [] : ['a call from a hidden number was not routed (HTTP '.$GLOBALS['status'].'): '.substr(shape($xml), 0, 120)], 'routed to 1004 as usual');
};
$tests['C5'] = function () {
    $bad = [];
    $make = ['ring group' => fn ($s) => ['ring_group', 'ring_group_id', ringGroup('simultaneous', ['fallback_action' => 'hangup'], $s), 'ring_groups'],
        'IVR' => fn ($s) => ['ivr_menu', 'ivr_menu_id', ivr('hangup', null, [], $s), 'ivr_menus'],
        'queue' => fn ($s) => ['call_queue', 'call_queue_id', queue(['fallback_action' => 'hangup'], $s), 'call_queues']];
    foreach ($make as $name => $build) {
        foreach (['switched off', 'deleted'] as $how) {
            [$type, $key, $id, $table] = $build($how === 'switched off' ? 'inactive' : 'active');
            $number = did($type, [$key => $id]);
            if ($how === 'deleted') {
                DB::table($table)->where('id', $id)->delete();
            }
            $xml = incoming($number);
            if (! says($xml) || dials($xml)) {
                $bad[] = "$name $how: no spoken message (HTTP {$GLOBALS['status']}): ".substr(shape($xml), 0, 100);
            }
        }
    }

    return verdict($bad, '6 of 6 gave a spoken message');
};

// D. Business hours. Wednesday 2026-12-16, opening hours 09:00-17:00 unless stated.
$office = fn (array $ranges = [['09:00:00', '17:00:00']], string $zone = 'UTC') => did('business_hours', ['business_hours_schedule_id' => hours(['extension', extId('1004')], ['extension', extId('1005')], $ranges, $zone)]);
$where = fn (string $xml) => str_contains($xml, '<Number>1004</Number>') ? 'open (1004)' : (str_contains($xml, '<Number>1005</Number>') ? 'closed (1005)' : 'nowhere: '.substr(shape($xml), 0, 100));
/** Asks at several moments; $cases is time => expected 'open' or 'closed'. */
$askAt = function (string $number, array $cases, string $zone = 'UTC') use ($where) {
    $bad = [];
    foreach ($cases as $at => $want) {
        setTime((string) $at, $zone);
        $got = $where(incoming($number));
        if (! str_starts_with($got, $want)) {
            $bad[] = "at $at expected $want, got $got";
        }
    }

    return $bad;
};
$tests['D1'] = fn () => verdict($askAt($office(), ['10:00:00' => 'open']), 'open now goes to 1004');
$tests['D2'] = fn () => verdict($askAt($office(), ['20:00:00' => 'closed']), 'closed now goes to 1005');
$tests['D3'] = fn () => verdict($askAt($office(), ['08:59:00' => 'closed', '09:01:00' => 'open', '16:59:00' => 'open', '17:01:00' => 'closed']), '4 of 4 right');
$tests['D4'] = fn () => verdict($askAt($office([['09:00:00', '12:00:00'], ['13:00:00', '17:00:00']]), ['12:30:00' => 'closed', '11:00:00' => 'open', '14:00:00' => 'open']), 'the break is closed');
$tests['D5'] = function () use ($office, $askAt) {
    $number = $office();
    row('business_hours_exceptions', ['business_hours_schedule_id' => DB::table('did_numbers')->where('phone_number', $number)->value('routing_config') ? json_decode(DB::table('did_numbers')->where('phone_number', $number)->value('routing_config'))->business_hours_schedule_id : 0,
        'date' => '2026-12-16', 'name' => 'FIRE holiday', 'type' => 'closed']);

    return verdict($askAt($number, ['10:00:00' => 'closed']), 'holiday is closed');
};
$tests['D6'] = function () use ($office, $askAt) {
    $number = $office();
    $scheduleId = json_decode(DB::table('did_numbers')->where('phone_number', $number)->value('routing_config'))->business_hours_schedule_id;
    $exception = row('business_hours_exceptions', ['business_hours_schedule_id' => $scheduleId, 'date' => '2026-12-16', 'name' => 'FIRE special', 'type' => 'special_hours']);
    row('business_hours_exception_time_ranges', ['business_hours_exception_id' => $exception, 'start_time' => '11:00:00', 'end_time' => '12:00:00']);

    return verdict($askAt($number, ['11:30:00' => 'open', '10:00:00' => 'closed']), 'special hours: open inside, closed outside');
};
$tests['D7'] = fn () => verdict($askAt($office([['09:00:00', '17:00:00']], 'Pacific/Auckland'), ['10:00:00' => 'closed']), 'closed at night in Auckland');
$tests['D8'] = function () {
    $p = places();
    $bad = [];
    foreach (['extension', 'ring_group', 'conference_room', 'ivr_menu', 'ai_assistant', 'ai_load_balancer', 'call_queue', 'unavailable'] as $type) {
        setTime('10:00:00');
        $schedule = hours([$type, $p[$type][0]], ['extension', extId('1005')]);
        if ($reason = wrongPlace($type, incoming(did('business_hours', ['business_hours_schedule_id' => $schedule])), $p)) {
            $bad[] = "$type: $reason";
        }
    }

    return verdict($bad, '8 of 8 right');
};

// E. Blocked callers. One of our numbers routed to 1004; the caller is made up.
$blockedCount = fn () => [DB::table('blocked_call_logs')->where('organization_id', ORG)->count(), (int) DB::table('inbound_blacklists')->where('organization_id', ORG)->sum('blocked_count')];
$myNumber = fn () => did('extension', ['extension_id' => extId('1004')]);
$tests['E1'] = function () use ($blockedCount, $myNumber) {
    $block = block('exact', '+15550107001');
    $before = $blockedCount();
    $xml = incoming($myNumber(), '+15550107001');
    $after = $blockedCount();
    $bad = [];
    if (dials($xml)) {
        $bad[] = 'the blocked caller was routed';
    }
    if ($after[0] !== $before[0] + 1) {
        $bad[] = 'the block was not logged';
    }
    if ($after[1] !== $before[1] + 1) {
        $bad[] = 'the block was not counted';
    }

    return verdict($bad, 'blocked, logged and counted');
};
$tests['E2'] = function () use ($myNumber) {
    block('prefix', '+1555010720');
    block('wildcard', '+155501073*9');
    $number = $myNumber();
    $bad = [];
    foreach (['+15550107201' => true, '+15550107339' => true, '+15550107300' => false, '+15550107100' => false] as $caller => $blocked) {
        if (dials(incoming($number, $caller)) === $blocked) {
            $bad[] = "$caller was ".($blocked ? 'not blocked' : 'blocked');
        }
    }

    return verdict($bad, 'only the matching callers are blocked (2 of 2 blocked, 2 of 2 let through)');
};
$tests['E3'] = function () use ($myNumber) {
    $number = $myNumber();
    $bad = [];
    block('exact', '+15550107401', 'drop');
    block('exact', '+15550107402', 'reject');
    block('exact', '+15550107403', 'torment');
    $drop = incoming($number, '+15550107401');
    $reject = incoming($number, '+15550107402');
    $torment = incoming($number, '+15550107403');
    if (! hangsUp($drop) || says($drop)) {
        $bad[] = 'drop is not a plain hang-up';
    }
    if (! says($reject) || ! hangsUp($reject)) {
        $bad[] = 'reject has no spoken message and hang-up';
    }
    if (! str_contains($torment, '<Conference') || ! str_contains($torment, '30')) {
        $bad[] = 'torment does not hold the caller in a room; the caller hears: '.substr(strip_tags($torment), 0, 80);
    }

    return verdict($bad, 'drop hangs up, reject speaks, torment holds the caller 30 seconds');
};
$tests['E4'] = function () {
    $one = did('extension', ['extension_id' => extId('1004')]);
    $two = did('extension', ['extension_id' => extId('1004')]);
    $entry = block('exact', '+15550107501', 'drop', 'active', false);
    row('inbound_blacklist_did_number', ['inbound_blacklist_id' => $entry, 'did_number_id' => DB::table('did_numbers')->where('phone_number', $one)->value('id')]);
    $bad = [];
    if (dials(incoming($one, '+15550107501'))) {
        $bad[] = 'not blocked on number 1';
    }
    if (! dials(incoming($two, '+15550107501'))) {
        $bad[] = 'blocked on number 2 too';
    }

    return verdict($bad, 'blocked on number 1, routed on number 2');
};
$tests['E5'] = function () use ($myNumber) {
    block('exact', '+15550107601', 'drop', 'inactive');

    return verdict(dials(incoming($myNumber(), '+15550107601')) ? [] : ['an inactive entry still blocked the caller'], 'routed as usual');
};

// F, H. What happens when nobody answers: ring group callback (F6) and queue wait time over (H12).
$tests['F6'] = function () {
    $p = places();
    $bad = [];
    $good = 0;
    foreach (['simultaneous', 'sequential', 'round_robin'] as $style) {
        foreach (FALLBACKS as $type) {
            $group = ringGroup($style, fallbackColumns($type, $p));
            $sessionData = json_encode(['ring_group_id' => $group, 'attempt_number' => 99, 'callback_type' => 'ring_group_fallback']);
            $xml = send('/api/callbacks/voice/ring-group-callback?ring_group_id='.$group.'&attempt_number=99', ['CallSid' => 'fire-'.++$GLOBALS['sid'], 'ring_group_id' => $group,
                'From' => '1004', 'To' => '1005', 'CallStatus' => 'no-answer', 'DialCallStatus' => 'no-answer', 'session_data' => $sessionData, 'attempt_number' => 99]);
            ($reason = wrongPlace($type, $xml, $p)) ? $bad[] = "$style to $type: $reason" : $good++;
        }
    }

    return verdict($bad, "$good of 24 right");
};
$tests['H12'] = function () {
    $p = places();
    $bad = [];
    foreach (FALLBACKS as $type) {
        $queue = queue(fallbackColumns($type, $p));
        $sid = 'fire-'.++$GLOBALS['sid'];
        row('queue_calls', ['call_queue_id' => $queue, 'call_id' => $sid, 'from_number' => '1004', 'to_number' => '1005', 'entered_at' => now()->subSeconds(100)]);
        $xml = send('/api/callbacks/voice/queue-poll', ['CallSid' => $sid, 'From' => '1004', 'To' => '1005', 'CallStatus' => 'in-progress',
            'session_data' => json_encode(['call_queue_id' => $queue, 'call_id' => $sid])]);
        if ($reason = wrongPlace($type, $xml, $p, true)) {
            $bad[] = "$type: $reason";
        }
    }

    return verdict($bad, '8 of 8 right');
};

// G. Menus: a key to every type (G4), the failover to every type (G8).
$tests['G4'] = function () {
    $p = places();
    $types = ['extension', 'ring_group', 'conference_room', 'ivr_menu', 'business_hours', 'ai_assistant', 'ai_load_balancer', 'call_queue', 'unavailable', 'hangup'];
    $bad = [];
    $good = 0;
    foreach ($types as $key => $type) {
        $digit = (string) ($key + 1 === 10 ? '*' : $key + 1);
        try {
            $menu = ivr();
            row('ivr_menu_options', ['ivr_menu_id' => $menu, 'input_digits' => $digit, 'destination_type' => $type, 'destination_id' => $p[$type][0] ?: 1, 'priority' => 1]);
        } catch (Throwable $e) {
            $bad[] = "$type: the menu cannot be set up with this key action (the database refuses it)";

            continue;
        }
        $sid = 'fire-'.++$GLOBALS['sid'];
        call(extNumber(ext('ivr', ['ivr_menu_id' => $menu])), '1004', 'subscriber', $sid);
        $xml = pressKey($menu, $sid, $digit);
        ($reason = wrongPlace($type, $xml, $p)) ? $bad[] = "$type: $reason" : $good++;
    }
    // The key 0 is a key like any other.
    $menu = ivr('hangup', null, ['0' => ['extension', extId('1004')]]);
    $sid = 'fire-'.++$GLOBALS['sid'];
    call(extNumber(ext('ivr', ['ivr_menu_id' => $menu])), '1004', 'subscriber', $sid);
    if (! str_contains(pressKey($menu, $sid, '0'), '<Number>1004</Number>')) {
        $bad[] = 'pressing key 0 is treated as pressing nothing';
    }

    return verdict($bad, "$good of 10 right");
};
$tests['G8'] = function () {
    $p = places();
    $types = ['extension', 'ring_group', 'conference_room', 'ivr_menu', 'business_hours', 'ai_assistant', 'ai_load_balancer', 'call_queue', 'unavailable', 'hangup'];
    $bad = [];
    $good = 0;
    foreach ($types as $type) {
        try {
            $menu = ivr($type, $p[$type][0] ?: null);
        } catch (Throwable $e) {
            $bad[] = "$type: the menu cannot be set up with this failover (the database refuses it)";

            continue;
        }
        $sid = 'fire-'.++$GLOBALS['sid'];
        $xml = call(extNumber(ext('ivr', ['ivr_menu_id' => $menu])), '1004', 'subscriber', $sid);
        for ($turn = 0; $turn < 5 && str_contains($xml, '<Gather'); $turn++) { // press nothing until the menu gives up
            $xml = pressKey($menu, $sid, '');
        }
        ($reason = wrongPlace($type, $xml, $p)) ? $bad[] = "$type: $reason" : $good++;
    }

    return verdict($bad, "$good of 10 right");
};

// J. Forwarding and extension types
$tests['J3'] = function () {
    $xml = call(extNumber(ext('forward', ['forward_to' => '+447700900123'])), '1004');

    return verdict(dials($xml) || ! says($xml) ? ['a forward to a country without an outbound rule was dialed: '.shape($xml)] : [], 'refused with a spoken message');
};
$tests['J4'] = function () {
    $a = (string) ($GLOBALS['next'] + 1);
    $b = (string) ($GLOBALS['next'] + 2);
    ext('forward', ['forward_to' => $b]);
    ext('forward', ['forward_to' => $a]);
    $xml = call($a, '1004');
    $second = call($b, '1004');
    $bad = [];
    foreach (['first' => $xml, 'second' => $second] as $which => $answer) {
        if (dials($answer) || ! says($answer)) {
            $bad[] = "$which hop did not end with a message: ".shape($answer);
        }
    }

    return verdict($bad, 'ends with a message, no loop');
};
$tests['J5'] = function () {
    $p = places();
    $bad = [];
    $good = 0;
    $cases = ['user' => ['extension', null], 'conference' => ['conference_room', null], 'ring_group' => ['ring_group', null], 'ivr' => ['ivr_menu', null],
        'ai_assistant' => ['ai_assistant', null], 'queue' => ['call_queue', null], 'ai_load_balancer' => ['ai_load_balancer', null]];
    foreach ($cases as $type => [$place]) {
        $cfg = ['conference' => ['conference_room_id' => $p['conference_room'][0]], 'ring_group' => ['ring_group_id' => $p['ring_group'][0]], 'ivr' => ['ivr_menu_id' => $p['ivr_menu'][0]],
            'queue' => ['call_queue_id' => $p['call_queue'][0]], 'ai_load_balancer' => ['ai_load_balancer_id' => $p['ai_load_balancer'][0]]][$type] ?? [];
        $more = $type === 'ai_assistant' ? ['ai_assistant_id' => $p['ai_assistant'][0]] : [];
        $number = extNumber(ext($type, $cfg, 'active', $more));
        if ($type === 'user') {
            $good++;

            continue;
        } // the user extension is the reference everything else is compared to
        ($reason = wrongPlace($place, call($number, '1004'), $p)) ? $bad[] = "$type: $reason" : $good++;
    }
    $xml = call(extNumber(ext('forward', ['forward_to' => '1005'])), '1004');
    str_contains($xml, '<Number>1005</Number>') ? $good++ : $bad[] = 'forward: not sent to 1005';
    $xml = call(extNumber(ext('custom_logic', [])), '1004');
    ! dials($xml) && ! str_contains($xml, '<Gather') ? $bad[] = 'custom logic: the extension type is not routed, answer: '.substr(shape($xml), 0, 100) : $good++;

    return verdict($bad, "$good of 9 right");
};

// K. AI assistants (the dummy provider, so no AI is ever reached)
$tests['K2'] = function () {
    $service = app(AlbsDistributionService::class);
    $assistants = [assistant(), assistant(), assistant()];
    $bad = [];
    $pick = function (string $strategy, array $weights) use ($service, $assistants) {
        $albs = AiAssistantLoadBalancer::withoutGlobalScopes()->find(balancer($strategy, array_map(null, $assistants, $weights)));
        $count = array_fill_keys($assistants, 0);
        for ($i = 0; $i < 20; $i++) {
            $chosen = $service->selectAssistant($albs)?->id;
            $count[$chosen] = ($count[$chosen] ?? 0) + 1;
        }

        return $count;
    };
    $c = $pick('round_robin', [1, 1, 1]);
    if (max($c) - min($c) > 1) {
        $bad[] = 'round robin is uneven: '.implode('/', $c);
    }
    $c = $pick('priority', [1, 1, 1]);
    if ($c[$assistants[0]] !== 20) {
        $bad[] = 'priority did not always pick the first assistant: '.implode('/', $c);
    }
    $c = $pick('percentage', [100, 0, 0]);
    if ($c[$assistants[0]] !== 20) {
        $bad[] = 'percentage 100/0/0 did not always pick the first: '.implode('/', $c);
    }
    $c = $pick('percentage', [50, 50, 0]);
    if ($c[$assistants[0]] < 3 || $c[$assistants[1]] < 3 || $c[$assistants[2]] > 0) {
        $bad[] = 'percentage 50/50/0 is off: '.implode('/', $c);
    }

    return verdict($bad, 'round robin even, priority first, percentage as set (20 picks each)');
};
$tests['K3'] = function () {
    $p = places();
    $down = assistant('inactive');
    $up = assistant();
    $bad = [];
    $work = balancer('priority', [[$down, 1], [$up, 1]], ['fallback_action' => 'extension', 'fallback_extension_id' => extId('1004')]);
    $reference = shape(call(extNumber(ext('ai_assistant', [], 'active', ['ai_assistant_id' => $up])), '1004', 'subscriber', 'fire-ref'));
    if (shape(call(extNumber(ext('ai_load_balancer', ['ai_load_balancer_id' => $work])), '1004', 'subscriber', 'fire-ref')) !== $reference) {
        $bad[] = 'first assistant down: the next one did not get the call';
    }
    $none = balancer('priority', [[$down, 1]], ['fallback_action' => 'extension', 'fallback_extension_id' => extId('1004')]);
    if (! str_contains(call(extNumber(ext('ai_load_balancer', ['ai_load_balancer_id' => $none])), '1005'), '<Number>1004</Number>')) {
        $bad[] = 'all assistants down: the fallback (1004) did not get the call';
    }

    return verdict($bad, 'next assistant, or else the fallback, gets the call (assistant switched off; a failure during the call is not covered)');
};

// M. Recording: 6 settings x 3 kinds of call
$tests['M1'] = function () {
    $bad = [];
    $good = 0;
    rule('44', null, 'fire-trunk');
    $mine = did('extension', ['extension_id' => extId('1004')]);
    $kinds = ['incoming' => fn () => incoming($mine), 'outgoing' => fn () => call('+447700900123', '1004'), 'internal' => fn () => call('1005', '1004')];
    $records = ['disabled' => [], 'inbound' => ['incoming'], 'outbound' => ['outgoing'], 'internal' => ['internal'], 'inbound_outbound' => ['incoming', 'outgoing'], 'all' => ['incoming', 'outgoing', 'internal']];
    foreach ($records as $mode => $recorded) {
        DB::table('cloudonix_settings')->where('organization_id', ORG)->update(['call_recording_mode' => $mode]);
        Cache::flush();
        foreach ($kinds as $kind => $go) {
            $isRecorded = str_contains($go(), 'record-from-answer');
            $isRecorded === in_array($kind, $recorded) ? $good++ : $bad[] = "setting $mode, $kind call: ".($isRecorded ? 'recorded but should not be' : 'not recorded');
        }
    }

    return verdict($bad, "$good of 18 right");
};

// N. Click-to-call API: nothing is sent to the queue (Queue::fake) and the transaction is rolled back, so no call is placed.
$apiKey = fn (array $grants) => app(ApiKeyService::class)->create(ORG, 'FIRE key', $grants, null)[1];
$originate = fn (?string $token, array $body, ?string $idempotencyKey = null) => (function () use ($token, $body, $idempotencyKey) {
    global $http;
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + ($token ? ['HTTP_AUTHORIZATION' => 'Bearer '.$token] : [])
        + ($idempotencyKey ? ['HTTP_IDEMPOTENCY_KEY' => $idempotencyKey] : []);
    ob_start();
    $res = $http->handle(Request::create('/api/v1/call-originations', 'POST', [], [], [], $headers, json_encode($body)));
    ob_end_clean();

    return $res;
})();
$write = ['call-originations'];
$grant = fn (array $names) => array_map(fn ($n) => ['resource' => $n, 'level' => 'write'], $names);
$tests['N6'] = function () use ($apiKey, $originate, $grant) {
    $good = $grant(['call-originations']);
    $external = $grant(['call-originations', 'call-originations-external']);
    $before = DB::table('call_originations')->count();
    $cases = ['no key' => [null, ['origin' => '1004', 'destination' => '1005']],
        'wrong rights' => [$apiKey($grant(['business-hours'])), ['origin' => '1004', 'destination' => '1005']],
        'unknown extension' => [$apiKey($good), ['origin' => '9199', 'destination' => '1005']],
        'number not allowed' => [$apiKey($external), ['origin' => '+447700900125', 'destination' => '1005']]];
    rule('44', null, 'fire-trunk');
    block('exact', '+447700900126');
    $cases['blocked number'] = [$apiKey($external), ['origin' => '+447700900126', 'destination' => '1005']];
    $bad = [];
    foreach ($cases as $what => [$token, $body]) {
        $status = $originate($token, $body)->getStatusCode();
        if ($status < 400 || $status >= 500) {
            $bad[] = "$what: answered $status instead of a refusal";
        }
    }
    if (DB::table('call_originations')->count() !== $before) {
        $bad[] = 'a refused request left a call behind';
    }
    if (Queue::pushedJobs() !== []) {
        $bad[] = 'a refused request queued a call';
    }

    return verdict($bad, '5 of 5 refused, nothing queued');
};
$tests['N7'] = function () use ($apiKey, $originate, $grant) {
    $token = $apiKey($grant(['call-originations']));
    $body = ['origin' => '1004', 'destination' => '1005'];
    $first = $originate($token, $body, 'fire-same-request');
    $second = $originate($token, $body, 'fire-same-request');
    $bad = [];
    if ($first->getStatusCode() !== 202) {
        $bad[] = 'first request answered '.$first->getStatusCode().': '.substr($first->getContent(), 0, 120);
    }
    if ($second->getStatusCode() !== 202) {
        $bad[] = 'second request answered '.$second->getStatusCode().': '.substr($second->getContent(), 0, 120);
    }
    if ($first->getContent() !== $second->getContent() || $second->headers->get('Idempotent-Replayed') !== 'true') {
        $bad[] = 'the second request was not recognised as the same one';
    }
    if (DB::table('call_originations')->where('origin', '1004')->where('destination', '1005')->where('created_at', '>=', now()->subMinute())->count() !== 1) {
        $bad[] = 'not exactly one call was made';
    }

    return verdict($bad, 'both answered 202, one call only');
};
$tests['N8'] = function () use ($apiKey, $originate, $grant) {
    $token = $apiKey($grant(['call-originations']));
    $bad = [];
    foreach (['max_concurrent' => 'max_per_minute', 'max_per_minute' => 'max_concurrent'] as $limited => $open) {
        config(["call_origination.$open" => 1000, "call_origination.$limited" => 3]);
        $inProgress = 0;
        $refused = null;
        for ($i = 0; $i < 60 && ! $refused; $i++) {
            $res = $originate($token, ['origin' => '1004', 'destination' => '1005']);
            $res->getStatusCode() === 202 ? $inProgress++ : $refused = $res;
        }
        if (! $refused || $refused->getStatusCode() !== 429 || ! $refused->headers->get('Retry-After')) {
            $bad[] = "limit $limited: no 'try again later' answer (status ".($refused?->getStatusCode() ?? 'none').') after '.$inProgress.' accepted';
        }
    }

    return verdict($bad, 'both limits refuse with 429 and a retry time');
};

// O. Auto dialer
$tests['O3'] = fn () => ['BLOCKED', 'The caller ID choice (round robin, random, least recently used) is made by the Go dialer worker (dialer-worker/internal/callerid), not by OPBX PHP code, so this script cannot run it.'];

// P. Call tracking: a tracking number routed by its campaign
$tests['P1'] = function () {
    $bad = [];
    foreach (['extension' => [['extension_id' => extId('1004')], '<Number>1004</Number>'], 'forward' => [['forward_to' => '+447700900123'], '<Number>+447700900123</Number>']] as $type => [$config, $want]) {
        $campaign = row('call_tracking_campaigns', ['name' => 'FIRE campaign', 'status' => 'active', 'destination_type' => $type, 'destination_config' => $config, 'conversion_rule' => [],
            'google_ads_upload_enabled' => 0, 'meta_upload_enabled' => 0]);
        $number = did('call_tracking');
        row('call_tracking_numbers', ['call_tracking_campaign_id' => $campaign, 'did_number_id' => DB::table('did_numbers')->where('phone_number', $number)->value('id'), 'status' => 'active']);
        if ($type === 'forward') {
            if (dials(incoming($number))) {
                $bad[] = 'forward: dialed without an outbound rule';
            }
            rule('44', null, 'fire-trunk');
        }
        if (! str_contains(incoming($number), $want)) {
            $bad[] = "$type: not sent to $want";
        }
    }

    return verdict($bad, '2 of 2 right, and no forward without an outbound rule (counting the call for the campaign happens after the call, not at routing)');
};
$tests['P2'] = function () {
    $campaign = row('call_tracking_campaigns', ['name' => 'FIRE campaign', 'status' => 'inactive', 'destination_type' => 'extension', 'destination_config' => ['extension_id' => extId('1004')],
        'conversion_rule' => [], 'google_ads_upload_enabled' => 0, 'meta_upload_enabled' => 0]);
    $number = did('call_tracking');
    row('call_tracking_numbers', ['call_tracking_campaign_id' => $campaign, 'did_number_id' => DB::table('did_numbers')->where('phone_number', $number)->value('id'), 'status' => 'active']);
    $xml = incoming($number);

    return verdict(dials($xml) || ! says($xml) ? ['a paused campaign still routed the call: '.shape($xml)] : [], 'spoken message, nothing dialed');
};

// ---- Run ----
$only = array_slice($argv, 1);
$ids = $only ?: array_keys($tests);
foreach ($ids as $id) {
    if (! isset($tests[$id])) {
        echo json_encode(['id' => $id, 'result' => 'BLOCKED', 'notes' => 'No such check in this script.'])."\n";

        continue;
    }
    $next = 9149;
    $GLOBALS['next'] = 9149;
    $GLOBALS['didCount'] = 0;
    $GLOBALS['n'] = 0;
    Cache::flush();
    DB::beginTransaction();
    try {
        [$result, $notes] = $tests[$id]();
    } catch (Throwable $e) {
        [$result, $notes] = ['FAIL', 'The check crashed: '.substr($e->getMessage(), 0, 200).' ('.basename($e->getFile()).':'.$e->getLine().')'];
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        } // nothing is ever committed
        Carbon::setTestNow();
    }
    echo json_encode(['id' => $id, 'result' => $result, 'notes' => $notes])."\n";
}

// ---- Clean up Redis: only keys that start with our own prefix ----
$redis = Redis::connection();
foreach ($redis->keys('*') as $key) {
    if (str_starts_with($key, 'firetest:')) {
        $redis->del(substr($key, strlen('firetest:')));
    }
}
