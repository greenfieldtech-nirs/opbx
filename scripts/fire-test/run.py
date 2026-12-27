#!/usr/bin/env python3
"""Runs the OPBX fire test (docs/testing/fire-test/PLAN.md) and writes a report of the run next to the plan.

    scripts/fire-test/run.py            every test
    scripts/fire-test/run.py --quick    only the tests marked with a star
    scripts/fire-test/run.py A2 G1      only these tests

Needs the test phones (docker/sip-phones), and OPBX_KEY and FIRE_OUTSIDE in .env.click-to-call.
"""
import base64
import datetime
import json
import math
import os
import pathlib
import re
import struct
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import wave

ROOT = pathlib.Path(__file__).resolve().parents[2]
PLAN = ROOT / 'docs/testing/fire-test/PLAN.md'
RUNS = PLAN.parent / 'runs'
RECORDINGS = ROOT / 'docker/sip-phones/recordings'
PHONES = ('1004', '1005', '1008', '1009', '2001')    # 1008 is a supervisor during the run; 2001 takes one call at a time
PAIR = ('1004', '1005')
TONES = {'4': 500, '5': 800, '8': 1100, '9': 1400, '1': 1700}    # the last digit of each phone, and its tone in Hz


def env(file, name):
    for line in (ROOT / file).read_text().splitlines():
        if line.startswith(name + '='):
            return line.split('=', 1)[1].strip().strip('\'"')
    sys.exit(f'{name} is missing in {file}')


KEY = env('.env.click-to-call', 'OPBX_KEY')
OUTSIDE = env('.env.click-to-call', 'FIRE_OUTSIDE')
os.environ.update(SIP_DOMAIN=env('.env.sip-phones', 'SIP_DOMAIN'), FIRE_OUTSIDE=OUTSIDE)

started = 0.0       # when the current test started
outside_calls = 0
TESTS = {}


class Failed(Exception):
    pass


def test(name):
    return lambda function: TESTS.setdefault(name, function)


def check(ok, message):
    if not ok:
        raise Failed(message)


def wait(condition, seconds, message):
    end = time.time() + seconds
    while time.time() < end:
        result = condition()
        if result:
            return result
        time.sleep(0.5)
    raise Failed(message)


# --- OPBX ---------------------------------------------------------------------------------------------------------

def opbx(*arguments):
    """Runs a command of opbx.php in the app container and returns its answer."""
    done = subprocess.run(['docker', 'exec', '-u', 'www-data', '-e', 'SIP_DOMAIN', '-e', 'FIRE_OUTSIDE', 'opbx_app', 'php', 'scripts/fire-test/opbx.php',
                           *arguments], capture_output=True, text=True)
    try:
        return json.loads(done.stdout.strip().splitlines()[-1])
    except (ValueError, IndexError):
        raise RuntimeError(f'opbx.php {" ".join(arguments)}: {(done.stdout + done.stderr)[-600:]}')


def utc(moment):
    return time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime(moment))


def call_log():
    return opbx('log', utc(started - 1))


def logged(disposition, **fields):
    """Waits until OPBX's call log has a call with this result."""
    wanted = dict(fields, disposition=disposition)
    calls = []

    def found():
        calls[:] = call_log()['calls']
        return any(all(str(call[k]) == v for k, v in wanted.items()) for call in calls)
    try:
        wait(found, 20, '')
    except Failed:
        seen = '; '.join(f'{c["from"]}→{c["to"]} {c["direction"]} {c["disposition"]}' for c in calls).replace(OUTSIDE, 'Outside') or 'nothing'
        seen = re.sub(r'\+?\d{7,}', '[number]', seen)    # the notes are copied to the public board
        raise Failed(f'call log has no {disposition} call {fields or ""}; it has: {seen}')


def queue_logged(disposition):
    wait(lambda: any(call['disposition'] == disposition for call in call_log()['queue']), 20, f'queue log does not say "{disposition}"')


def api(path='', body=None):
    request = urllib.request.Request(f'http://localhost/api/v1/call-originations{path}', json.dumps(body).encode() if body else None,
                                     {'Authorization': f'Bearer {KEY}', 'Accept': 'application/json', 'Content-Type': 'application/json'})
    try:
        answer = json.load(urllib.request.urlopen(request, timeout=15))
    except urllib.error.HTTPError as error:
        raise Failed(f'the API answered {error.code}: {error.read().decode()[:200]}')
    return answer.get('data', answer)


def click(origin, destination):
    """Starts a call with the click-to-call API and returns its ID."""
    global outside_calls
    outside_calls += OUTSIDE in (origin, destination)
    number = lambda party: f'+{party}' if party == OUTSIDE else party
    return api(body={'origin': number(origin), 'destination': number(destination)})['id']


def click_ended(call, outcome):
    last = wait(lambda: (lambda c: c if c['ended_at'] else None)(api(f'/{call}')), 40, 'the API never says the call ended')
    check(last['outcome'] == outcome, f'the API says "{last["outcome"]}", not "{outcome}"')


# --- Phones -------------------------------------------------------------------------------------------------------

def container(phone):
    return f'opbx-sip-phones-phone-{phone}-1'


def tell(phone, command):
    subprocess.run(['docker', 'exec', container(phone), 'sh', '-c', f'echo "{command}" > /tmp/keys'], capture_output=True)


def dial(phone, number):
    tell(phone, f'/dial {number}')


def press(phone, keys):
    for key in keys:
        tell(phone, f'/sndcode {key}')
        time.sleep(0.4)


def hang_up(*phones):
    for phone in phones or PHONES:
        tell(phone, '/hangupall')


def phone_log(phone, since):
    stamp = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(since))
    done = subprocess.run(['docker', 'logs', '-t', '--since', stamp, container(phone)], capture_output=True, text=True, errors='replace')
    for line in re.sub(r'\x1b\[[0-9;]*m', '', done.stdout + done.stderr).replace('\r', '').splitlines():
        stamp, _, text = line.partition(' ')
        moment = re.match(r'(.{19})\.(\d{6})\d*(Z|[+-]\d\d:\d\d)', stamp)
        if moment:
            zone = moment[3].replace('Z', '+00:00')
            yield datetime.datetime.fromisoformat(f'{moment[1]}.{moment[2]}{zone}').timestamp(), text


def events(phone, kind):
    """Times since the test started at which the phone 'rang', 'dialed', was 'answered' (either side) or its call 'ended'.
    The kind 'call_id' gives the SIP Call-ID of each of its calls instead."""
    found, calls, pending = [], set(), None
    for moment, text in phone_log(phone, started):
        if text.startswith('INVITE sip:'):
            pending = 'rang' if text.startswith(f'INVITE sip:{phone}-0x') else 'dialed'
        elif text.startswith('Call-ID:') and pending:
            if text not in calls:
                found.append((pending, moment))
                found.append(('call_id', text.split(':', 1)[1].strip()))
            calls.add(text)
            pending = None
        elif 'Call established' in text:
            found.append(('answered', moment))
        elif 'session closed' in text or ' terminated (duration' in text:
            found.append(('ended', moment))
    return [value for name, value in found if name == kind and (kind == 'call_id' or value >= started)]


def rang(phone, seconds=25, times=1):
    return wait(lambda: len(events(phone, 'rang')) >= times and events(phone, 'rang')[-1], seconds, f'{phone} did not ring')


def answered(phone, seconds=25, times=1):
    return wait(lambda: len(events(phone, 'answered')) >= times and events(phone, 'answered')[-1], seconds, f'{phone} has no call')


def ended(phone, seconds=15):
    return wait(lambda: events(phone, 'ended') and events(phone, 'ended')[-1], seconds, f'the call of {phone} did not end')


def silent(phone):
    check(not events(phone, 'rang'), f'{phone} rang, and should not')


def loudness_at(hz, samples, rate):
    factor = 2 * math.cos(2 * math.pi * hz / rate)
    a = b = 0.0
    for sample in samples:
        a, b = sample + factor * a - b, a
    return (a * a + b * b - factor * a * b) * 2 / (len(samples) * (sum(s * s for s in samples) or 1))


def sound_of(file):
    """The sample rate of a recording, and its samples cut into seconds."""
    with wave.open(str(file)) as recording:
        rate, channels = recording.getframerate(), recording.getnchannels()
        raw = recording.readframes(recording.getnframes())
    samples = struct.unpack(f'<{len(raw) // 2}h', raw)[::channels]
    return rate, [samples[i:i + rate] for i in range(0, len(samples) - rate + 1, rate)]


def heard(phone):
    """What the phone heard in its last call, one letter per second:
    the last digit of a phone = its tone, r = ringing, v = voice or music, . = silence."""
    file = RECORDINGS / f'{phone}-heard.wav'
    if not file.exists() or file.stat().st_mtime < started:
        return ''
    rate, seconds = sound_of(file)

    def letter(second):
        if max(map(abs, second)) < 300:
            return '.'
        for digit, hz in TONES.items():
            if loudness_at(hz, second, rate) > 0.4:
                return digit
        return 'r' if loudness_at(440, second, rate) + loudness_at(480, second, rate) > 0.4 else 'v'
    return ''.join(map(letter, seconds))


def hears(phone, sound, seconds=3):
    sounds = heard(phone)
    check(sounds.count(sound) >= seconds, f'{phone} did not hear {"voice or music" if sound == "v" else "the phone ending in " + sound}; it heard "{sounds}"')


def hears_only(phone, sound):
    """The phone hears this and none of the other phones."""
    hears(phone, sound)
    check(not set(heard(phone)) & (set(TONES) - {sound}), f'{phone} hears another call too: "{heard(phone)}"')


def talk(seconds=6, pair=PAIR):
    """Lets two phones talk, hangs up and checks that they heard each other."""
    first, second = pair
    time.sleep(seconds)
    hang_up()
    ended(first), ended(second)
    time.sleep(1)
    hears(first, second[-1]), hears(second, first[-1])


def talk_outside(phone, seconds=10):
    """The same with the outside number. What the outside side hears cannot be measured."""
    time.sleep(seconds)
    hang_up()
    ended(phone)
    time.sleep(1)
    hears(phone, 'v')


def stop_phone(phone):
    subprocess.run(['docker', 'stop', '-t', '2', container(phone)], capture_output=True)


def start_phone(phone):
    since = time.time()
    subprocess.run(['docker', 'start', container(phone)], capture_output=True)
    wait(lambda: any('registered successfully' in text for _, text in phone_log(phone, since)), 30, f'{phone} did not register within 30 seconds')


def transfer(phone, destination):
    """The phone transfers its first call: to a number, or to the phone it has called since ('consult')."""
    calls = events(phone, 'call_id')
    path, body = ('/attended', {'consult_call_id': calls[-1]}) if destination == 'consult' else ('', {'destination': destination})

    def accepted():
        answer.update(opbx('post', phone, f'/api/v1/webphone/transfer{path}', json.dumps({'call_id': calls[0], **body})))
        return answer['status'] != 404    # 404: Cloudonix has not reported the call yet; the web phone tries again too
    answer = {}
    wait(accepted, 12, 'OPBX does not find the call to transfer')
    check(answer['status'] == 200, f'OPBX refused the transfer: {answer}')
    hang_up(phone)


def settle():
    """After a test: no call left, phones answer by themselves again."""
    for phone in PHONES:
        tell(phone, '/answermode auto')
    for _ in range(2):
        hang_up()
        for _ in range(8):
            if not opbx('log', utc(time.time()))['live']:
                time.sleep(2)
                return
            time.sleep(1)
        opbx('hangup')


# --- A. Extension to extension --------------------------------------------------------------------------------------

@test('A1')
def phones_register():
    for phone in PHONES:
        stop_phone(phone)
    for phone in PHONES:
        start_phone(phone)


@test('A2')
def extension_to_extension(caller='1004', called='1005'):
    dial(caller, called)
    rang(called), answered(called)
    talk()
    logged('ANSWER', **{'from': caller, 'to': called})


@test('A3')
def other_direction():
    extension_to_extension('1005', '1004')


@test('A4')
def caller_hangs_up_while_it_rings():
    tell('1005', '/answermode manual')
    dial('1004', '1005')
    rang('1005')
    time.sleep(3)
    hang_up('1004')
    wait(lambda: any(text.startswith('CANCEL') for _, text in phone_log('1005', started)), 10, '1005 keeps ringing')
    logged('CANCEL')


@test('A5')
def no_answer():
    tell('1005', '/answermode manual')
    dial('1004', '1005')
    began = rang('1005')
    seconds = ended('1004', 60) - began
    check(20 <= seconds <= 40, f'ended after {seconds:.0f} seconds')
    logged('NOANSWER')


@test('A6')
def called_phone_rejects():
    tell('1005', '/answermode manual')
    dial('1004', '1005')
    rang('1005')
    time.sleep(2)
    tell('1005', '/hangup')
    ended('1004', 8)
    logged('BUSY')


@test('A7')
def called_phone_is_busy():
    dial('1004', '2001')
    answered('2001')
    dial('1005', '2001')
    ended('1005', 40)
    check(not events('1004', 'ended'), 'the first call was cut off')
    talk(pair=('1004', '2001'))
    logged('ANSWER'), logged('BUSY')


@test('A8')
def called_phone_is_off():
    stop_phone('1005')
    try:
        dial('1004', '1005')
        ended('1004', 60)
        wait(lambda: not call_log()['live'], 20, 'the call stays open in Live Calls')
    finally:
        start_phone('1005')


@test('A9')
def unknown_or_inactive_extension():
    for number in ('9149', '9109'):
        dial('1004', number)
        wait(lambda: len(events('1004', 'dialed')) >= (1 if number == '9149' else 2), 10, 'the phone did not dial')
        wait(lambda: events('1004', 'ended') and events('1004', 'ended')[-1] > events('1004', 'dialed')[-1], 40, f'the call to {number} did not end')
        time.sleep(1)
        hears('1004', 'v', 1)
    silent('1005')


# --- B. Outgoing calls ----------------------------------------------------------------------------------------------

@test('B1')
def extension_calls_outside():
    global outside_calls
    outside_calls += 1
    dial('1004', OUTSIDE)
    answered('1004', 40)
    talk_outside('1004')
    logged('ANSWER', direction='outgoing')


# --- F. Ring groups. The caller is Outside, so 1004 and 1005 are both free to be members. --------------------------

@test('F1')
def all_ring_together():
    tell('1004', '/answermode manual')
    tell('1005', '/answermode manual')
    click(OUTSIDE, '9111')
    first, second = rang('1004', 45), rang('1005')
    check(abs(first - second) < 4, 'the phones did not ring at the same time')
    time.sleep(2)
    tell('1005', '/accept')
    wait(lambda: any(text.startswith('CANCEL') for _, text in phone_log('1004', started)), 10, '1004 keeps ringing')
    talk_outside('1005')
    logged('ANSWER')


@test('F2')
def one_after_the_other():
    tell('1005', '/answermode manual')
    click(OUTSIDE, '9113')
    first = rang('1005', 45)
    second = rang('1004', 40)
    check(second - first > 7, '1004 did not wait for its turn')
    talk_outside('1004')


@test('F3')
def round_robin():
    order = []
    for _ in range(3):
        global started
        started = time.time()
        click(OUTSIDE, '9114')
        order.append(wait(lambda: next((p for p in PHONES if events(p, 'rang')), None), 45, 'no phone rang'))
        time.sleep(3)
        settle()
    check(all(a != b for a, b in zip(order, order[1:])), f'first phone to ring: {", ".join(order)}')


@test('F4')
def nobody_answers():
    tell('1005', '/answermode manual')
    click(OUTSIDE, '9115')
    rang('1005', 45), rang('1004', 40)
    talk_outside('1004')


@test('F5')
def one_member_is_off():
    stop_phone('1005')
    try:
        click(OUTSIDE, '9111')
        rang('1004', 30)
        talk_outside('1004')
    finally:
        start_phone('1005')


@test('F7')
def outside_calls_the_group():
    click(OUTSIDE, '9112')
    rang('1005', 45)
    talk_outside('1005')
    logged('ANSWER')


# --- G. IVR menus ---------------------------------------------------------------------------------------------------

def menu(number, *keys):
    """1004 calls a menu and presses each key four seconds after the previous one."""
    dial('1004', number)
    answered('1004')
    for key in keys:
        time.sleep(4)
        press('1004', key)


@test('G1')
def press_a_key(*keys):
    menu('9121', *(keys or '1'))
    rang('1005')
    talk()
    hears('1004', 'v', 2)
    logged('ANSWER')


@test('G2')
def key_to_a_ring_group():
    press_a_key('2')


@test('G3')
def key_to_an_outside_number():
    global outside_calls
    outside_calls += 1
    menu('9121', '3')
    time.sleep(25)
    check(not events('1004', 'ended'), 'the call ended before Outside answered')
    hang_up()
    ended('1004')
    time.sleep(1)
    check('v' in heard('1004')[-8:], f'no voice from Outside at the end; 1004 heard "{heard("1004")}"')


@test('G5')
def wrong_key_then_a_right_one():
    press_a_key('9', '1')


@test('G6')
def no_key_at_all():
    menu('9121')
    rang('1005', 70)
    talk()


@test('G7')
def only_wrong_keys():
    menu('9121', '9', '9')
    rang('1005', 40)
    talk()


@test('G9')
def menu_in_a_menu():
    press_a_key('4', '1')


@test('G10')
def recorded_and_spoken_prompt():
    for number in ('9123', '9121'):
        menu(number)
        time.sleep(6)
        settle()
        hears('1004', 'v')
    return 'a person has to judge which prompt was played'


# --- H. Call queues -------------------------------------------------------------------------------------------------

def agent(queue, state, phone='1005'):
    opbx('agent', queue, phone, state)


@test('H1')
def agent_is_free():
    agent('queue', 'available')
    dial('1004', '9131')
    rang('1005')
    talk()
    queue_logged('answered')


@test('H2')
def wait_then_answer():
    agent('queue', 'logged_out')
    dial('1004', '9131')
    answered('1004')
    time.sleep(15)
    silent('1005')
    agent('queue', 'available')
    rang('1005')
    talk()
    hears('1004', 'v', 5)


@test('H3')
def ring_all():
    for phone in PAIR:
        tell(phone, '/answermode manual')
        agent('ring all', 'available', phone)
    click(OUTSIDE, '9135')
    rang('1004', 45), rang('1005', 10)
    tell('1005', '/accept')
    wait(lambda: any(text.startswith('CANCEL') for _, text in phone_log('1004', started)), 10, '1004 keeps ringing')
    talk_outside('1005')


@test('H4')
def right_agent_is_chosen():
    """1008 calls. Round robin: the agents take turns. The other two: 1005 takes two calls alone, then 1004 has to get the next two."""
    global started
    failed = []
    for name, number in (('round robin', '9138'), ('least talk time', '9136'), ('fewest calls', '9137')):
        took = []
        for i in range(4):
            agent(name, 'available', '1005')
            agent(name, 'available' if i > 1 or name == 'round robin' else 'logged_out', '1004')
            started = time.time()
            dial('1008', number)
            took.append(wait(lambda: next((phone for phone in PAIR if events(phone, 'answered')), None), 40, f'{name}: no agent got call {i + 1}'))
            time.sleep(8 if i < 2 else 3)
            settle()
            time.sleep(3)
        right = took[0] != took[1] and took[:2] == took[2:] if name == 'round robin' else took == ['1005', '1005', '1004', '1004']
        if not right:
            failed.append(f'{name}: {", ".join(took)}')
    check(not failed, '; '.join(failed))


@test('H5')
def agent_does_not_answer():
    tell('1005', '/answermode manual')
    agent('queue', 'available')
    dial('1004', '9131')
    rang('1005')
    rang('1005', 60, times=2)
    check(not events('1004', 'ended'), 'the caller lost the call')
    tell('1005', '/accept')
    talk()


@test('H6')
def waiting_time_is_over():
    agent('short wait', 'logged_out')
    call = click(OUTSIDE, '9132')
    wait(lambda: call_log()['queue'], 45, 'the call did not enter the queue')
    entered = time.time()
    seconds = rang('1004', 45) - entered
    talk_outside('1004')
    check(8 <= seconds <= 25, f'1004 rang after {seconds:.0f} seconds, the limit is 15')
    queue_logged('overflow')
    click_ended(call, 'answered')


@test('H7')
def caller_gives_up():
    agent('queue', 'logged_out')
    dial('1004', '9131')
    answered('1004')
    time.sleep(8)
    hang_up('1004')
    queue_logged('abandoned')
    agent('queue', 'available')
    time.sleep(10)
    silent('1005')


@test('H8')
def first_come_first_served():
    agent('queue', 'logged_out')
    click(OUTSIDE, '9131')
    wait(lambda: len(call_log()['queue']) == 1, 45, 'Outside did not enter the queue')
    dial('1004', '9131')
    wait(lambda: len(call_log()['queue']) == 2, 25, '1004 did not enter the queue')
    agent('queue', 'available')
    answered('1005')
    time.sleep(8)
    hang_up('1005')
    ended('1005')
    hears('1005', 'v')
    answered('1005', 40, times=2)
    talk()


@test('H9')
def wrap_up_time():
    agent('wrap-up', 'available')
    dial('1004', '9133')
    rang('1005')
    time.sleep(5)
    hang_up()
    free = ended('1005')
    time.sleep(3)
    dial('1004', '9133')
    seconds = rang('1005', 50, times=2) - free
    check(seconds > 17, f'1005 rang again after {seconds:.0f} seconds, the wrap-up time is 20')


@test('H10')
def agent_logged_out():
    agent('queue', 'available')
    agent('queue', 'logged_out')
    dial('1004', '9131')
    answered('1004')
    time.sleep(15)
    silent('1005')


@test('H11')
def place_in_line_and_own_hold_music():
    agent('place in line', 'logged_out')
    dial('1004', '9134')
    answered('1004')
    time.sleep(25)
    hang_up()
    ended('1004')
    time.sleep(1)
    hears('1004', 'v', 15)
    return 'a person has to judge if it was the announcement and the own music'


# --- I. Conference rooms --------------------------------------------------------------------------------------------

@test('I1')
def three_people_in_a_room():
    click(OUTSIDE, '9141')
    wait(lambda: call_log()['live'], 45, 'Outside did not join')
    time.sleep(10)
    dial('1004', '9141'), dial('1005', '9141')
    answered('1004'), answered('1005')
    talk(15)
    return 'that Outside is heard by both has to be judged by a person'


@test('I2')
def conference_pin():
    for phone in PAIR:
        dial(phone, '9142')
        answered(phone)
        time.sleep(6)
        press(phone, '4321#')
    talk(10)
    settle()
    global started
    started = time.time()
    dial('1004', '9142')
    answered('1004')
    for _ in range(3):
        time.sleep(8)
        check(not events('1004', 'ended'), 'thrown out before the third wrong PIN')
        press('1004', '1111#')
    ended('1004', 20)


@test('I3')
def wait_for_the_host():
    dial('1004', '9143')
    answered('1004')
    time.sleep(22)
    dial('1005', '9143')
    answered('1005')
    time.sleep(6)
    press('1005', '9876#')
    talk(10)
    hears('1004', 'v', 8)


@test('I4')
def room_is_full():
    for phone in PAIR:
        dial(phone, '9145')
        answered(phone)
    time.sleep(3)
    dial('1008', '9145')
    time.sleep(10)
    talk()
    check('8' not in heard('1004') + heard('1005'), 'the people in the room hear 1008')
    check(not set('45') & set(heard('1008')), f'1008 got in: it heard "{heard("1008")}"')


@test('I5')
def muted_on_entry():
    dial('1004', '9144')
    answered('1004')
    dial('1005', '9144')
    answered('1005')
    time.sleep(6)
    press('1005', '9876#')
    time.sleep(15)
    hang_up()
    ended('1004'), ended('1005')
    time.sleep(1)
    hears('1004', '5')
    check('4' not in heard('1005'), f'the host hears the muted guest: "{heard("1005")}"')
    return 'the join and leave sounds have to be judged by a person'


# --- J. Forwarding --------------------------------------------------------------------------------------------------

@test('J1')
def forward_to_an_extension():
    dial('1004', '9101')
    rang('1005')
    talk()
    logged('ANSWER')


@test('J2')
def forward_outside():
    global outside_calls
    outside_calls += 1
    dial('1004', '9102')
    answered('1004', 40)
    talk_outside('1004')
    logged('ANSWER', direction='outgoing')    # a spoken error also sounds like a voice


# --- L. During a call -----------------------------------------------------------------------------------------------

@test('L1')
def direct_transfer():
    dial('1004', '1005')
    answered('1005')
    time.sleep(4)
    transfer('1005', '1008')
    rang('1008'), ended('1005'), answered('1008')
    talk(pair=('1004', '1008'))


@test('L2')
def transfer_after_asking_first():
    dial('1004', '1005')
    answered('1005')
    time.sleep(4)
    dial('1005', '1008')
    answered('1008')
    time.sleep(4)
    transfer('1005', 'consult')
    time.sleep(4)
    talk(pair=('1004', '1008'))


@test('L3')
def transfer_that_fails():
    global started
    failed = []
    tell('2001', '/answermode manual')
    dial('1004', '1005')
    answered('1005')
    time.sleep(4)
    transfer('1005', '2001')
    rang('2001')
    time.sleep(40)
    if events('1004', 'ended'):
        failed.append('nobody answers the transferred call: 1004 is cut off')
    settle()
    started = time.time()
    dial('1004', '1005')
    answered('1005')
    time.sleep(4)
    transfer('1005', '9149')
    time.sleep(8)
    settle()
    if 'v' not in heard('1004')[-12:]:
        failed.append(f'transfer to a number that does not exist: 1004 gets no message; it heard "{heard("1004")}"')
    check(not failed, '; '.join(failed))


def coach(phone, policy, party=None):
    """1004 and 1005 talk; the phone dials in as a supervisor does. Returns what the three phones heard."""
    global started
    started = time.time()
    dial('1004', '1005')
    answered('1005')
    session = wait(lambda: call_log()['sessions'], 15, 'the call is not in Live Calls')[0]
    target = opbx('post', 'owner', f'/api/v1/session-updates/{session}/coach-target', json.dumps({'policy': policy} | ({'whisper_party': party} if party else {})))
    check(target['status'] == 200, f'OPBX gives no number to dial: {target["body"]}')
    time.sleep(3)
    dial(phone, target['body']['data']['destination'])
    answered(phone)
    time.sleep(12)
    settle()
    return heard('1004'), heard('1005'), heard(phone)


def mixed(phone, hz):
    """Whether the phone heard this tone, also when another one sounds with it."""
    rate, seconds = sound_of(RECORDINGS / f'{phone}-heard.wav')
    return sum(loudness_at(hz, second, rate) > 0.1 for second in seconds) >= 3


@test('L4')
def supervisor_listens_whispers_and_joins():
    failed = []
    for policy, party, expected in (('spy', None, ()), ('whisper', 'caller', ('1004',)), ('whisper', 'callee', ('1005',)), ('barge', None, PAIR)):
        coach('1008', policy, party)
        hearing = tuple(phone for phone in PAIR if mixed(phone, TONES['8']))
        name = {'spy': 'listen', 'barge': 'join'}.get(policy, f'whisper to the {party}')
        if hearing != expected:
            failed.append(f'{name}: 1008 is heard by {" and ".join(hearing) or "nobody"}')
        if not all(mixed('1008', TONES[phone[-1]]) for phone in PAIR):
            failed.append(f'{name}: 1008 does not hear both; it heard "{heard("1008")}"')
    check(not failed, '; '.join(failed))


@test('L5')
def not_a_supervisor():
    for policy in ('spy', 'barge'):
        first, second, listener = coach('1009', policy)
        check(not mixed('1009', 500) and not mixed('1009', 800), f'1009 hears the call: "{listener}"')
        check(not mixed('1004', 1400) and not mixed('1005', 1400), 'the call hears 1009')


@test('L6')
def hang_up_from_live_calls():
    dial('1004', '1005')
    answered('1005')
    wait(lambda: call_log()['live'], 15, 'the call is not in Live Calls')
    opbx('hangup')
    ended('1004'), ended('1005')
    wait(lambda: not call_log()['live'], 20, 'the call stays in Live Calls')


# --- M. Recording and voicemail -------------------------------------------------------------------------------------

@test('M2')
def recording_is_kept():
    opbx('set', 'recording', 'all')
    try:
        dial('1004', '1005')
        answered('1005')
        talk(10)
        wait(lambda: any(call['recording_stored_path'] for call in call_log()['calls']), 90, 'OPBX has no recording of the call')
    finally:
        opbx('set', 'recording', 'disabled')
    return 'the file is stored; the sound in it has to be judged by a person'


APP_LOG = ROOT / 'storage/logs/laravel.log'
LOGGING = ('opbx_nginx', 'opbx_app', 'opbx_queue_worker', 'opbx_queue_worker_long')
# A field name with its value hidden by OPBX ("[redacted]") is fine; a value or a recording address is not.
AUDIO_ADDRESS = re.compile(r'''(?:Recording(?:Sid|Url)["']?\s*[:=]\s*["']?(?!\[redacted\]|null)[\w/]|raw-recordings|[?&]sig=(?!\[redacted\]))''')
TEST_SUITE_LINE = re.compile(r'^\[[^\]]+\] testing\..*$', re.M)    # ./run-tests.sh writes to the same laravel.log


def opbx_api(who, method, path):
    """The OPBX API as the owner or as the user of a phone: the status and the body in bytes."""
    answer = opbx('api', who, method, path)
    return answer['status'], base64.b64decode(answer['body'])


def mailbox(who):
    """The newest voicemail messages of extension 1005 that this user may see."""
    status, body = opbx_api(who, 'GET', '/api/v1/voicemail-messages')
    check(status == 200, f'the voicemail list answered {status}')
    return [m for m in json.loads(body)['data'] if m['extension']['extension_number'] == '1005']


def beeped(file):
    """A tenth of a second of the 700 Hz beep is somewhere in the recording."""
    rate, seconds = sound_of(file)
    samples, step = [s for second in seconds for s in second], rate // 10
    tenths = (samples[i:i + step] for i in range(0, len(samples) - step + 1, step))
    return any(max(map(abs, tenth)) >= 300 and loudness_at(700, tenth, rate) > 0.6 for tenth in tenths)


def seconds_of_tone(audio, hz):
    with tempfile.TemporaryDirectory() as folder:
        source, decoded = pathlib.Path(folder, 'message'), pathlib.Path(folder, 'message.wav')
        source.write_bytes(audio)
        done = subprocess.run(['ffmpeg', '-loglevel', 'error', '-i', str(source), '-ac', '1', '-ar', '8000', '-c:a', 'pcm_s16le', str(decoded)],
                              capture_output=True, text=True)
        check(done.returncode == 0, 'the audio of the message does not open')
        rate, seconds = sound_of(decoded)
    return sum(max(map(abs, second)) >= 300 and loudness_at(hz, second, rate) > 0.4 for second in seconds)


def logs_since(offset, moment):
    """What the app, nginx and the queue workers wrote since then."""
    with APP_LOG.open('rb') as file:
        file.seek(offset if offset <= APP_LOG.stat().st_size else 0)    # 0: the log was rotated
        texts = [TEST_SUITE_LINE.sub('', file.read().decode(errors='replace'))]
    for name in LOGGING:
        done = subprocess.run(['docker', 'logs', '--since', utc(moment).replace(' ', 'T') + 'Z', name], capture_output=True, text=True, errors='replace')
        check(done.returncode == 0, f'the log of {name} cannot be read')
        texts.append(done.stdout + done.stderr)
    return '\n'.join(texts)


def emailed(message):
    """Waits until OPBX is done with the email of the message."""
    state = {}

    def settled():
        state.update(opbx('email', str(message)))
        return state['email_settled_at']
    wait(settled, 60, 'the email was not sent within 60 seconds')
    check(state['email_attempts'] >= 1, 'OPBX skipped the email')
    return state['email_attempts']


@test('M3')
def voicemail():
    """One call: 1005 declines (busy), 1004 leaves its tone as the message. With FIRE_EMAIL set, the message is also
    emailed to that address. Without it 1005 has no user during the call, so no email can be sent."""
    address = os.environ.get('FIRE_EMAIL', '')
    log_start = APP_LOG.stat().st_size
    who = '1005' if address else 'owner'
    provider = temporary = None
    if address:
        provider = opbx('email-provider')
        check(provider, 'FIRE_EMAIL is set, but OPBX has no email provider')
        opbx('mailto', address)
    else:
        temporary = opbx('set', 'user_1005', '')
    before, new = set(), lambda: []
    try:
        before = {m['id'] for m in mailbox(who)}
        new = lambda: [m for m in mailbox(who) if m['id'] not in before]
        opbx('set', 'voicemail_1005', '1')
        tell('1005', '/answermode manual')
        dial('1004', '1005')
        rang('1005')
        tell('1005', '/hangup')    # declines the call: busy
        answered('1004', 10)
        time.sleep(15)    # the greeting, the beep, then about 8 seconds of 1004's tone as the message
        hang_up('1004')
        ended('1004')
        found = wait(new, 60, 'no new message was listed within 60 seconds')
        check(len(found) == 1, f'{len(found)} new messages instead of one')
        message = found[0]
        # Before any other check: a failure deletes the message, and a message not yet sent is then never emailed.
        attempts = emailed(message['id']) if address else None
        check(message['caller_number'] == '1004', 'the message does not name 1004 as the caller')
        check(message['state'] == 'new' and message['audio_available'], f'the message is "{message["state"]}", audio available: {message["audio_available"]}')
        check(6 <= message['duration_seconds'] <= 20, f'the message is {message["duration_seconds"]} seconds long')
        hears('1004', 'v', 2)
        check(beeped(RECORDINGS / '1004-heard.wav'), '1004 heard no beep')
        path = f'/api/v1/voicemail-messages/{message["id"]}'
        status, audio = opbx_api(who, 'GET', f'{path}/audio')
        check(status == 200, f'the audio answered {status}')
        tone = seconds_of_tone(audio, TONES['4'])
        check(tone >= 3, f'the audio holds {tone} seconds of the tone of 1004')
        check(json.loads(opbx_api(who, 'GET', path)[1])['data']['state'] == 'heard', 'playing did not mark the message as heard')
        wait(lambda: any(c['from'] == '1004' and c['to'] == '1005' and c['went_to_voicemail'] for c in call_log()['calls']), 20,
             'the call record is not marked as voicemail')
        note = 'no email, 1005 had no user'
        if address:
            note = f'email handed to {provider} at attempt {attempts}; arrival and attachment are checked by a person'
        leaks = len(AUDIO_ADDRESS.findall(logs_since(log_start, started)))
        check(not leaks, f'the logs hold {leaks} audio addresses, RecordingSids or signatures')
        return f'message of {message["duration_seconds"]} s, {note}'
    finally:
        try:
            for message in new():    # only what this test made
                status = opbx_api(who, 'DELETE', f'/api/v1/voicemail-messages/{message["id"]}')[0]
                check(status == 204, f'deleting the test message answered {status}')
        finally:
            opbx('set', 'voicemail_1005', '0')
            if temporary:
                opbx('set', 'user_1005', str(temporary))


# --- N. Click-to-call API -------------------------------------------------------------------------------------------

@test('N1')
def click_extension_to_extension():
    call = click('1004', '1005')
    check(rang('1004') < rang('1005'), '1005 rang before 1004')
    talk()
    click_ended(call, 'answered')


@test('N2')
def click_outside_and_back():
    global started
    for origin, destination in (('1004', OUTSIDE), (OUTSIDE, '1004')):
        started = time.time()
        call = click(origin, destination)
        answered('1004', 45)
        talk_outside('1004', 15)
        click_ended(call, 'answered')
        settle()


@test('N3')
def click_to_everything():
    global started
    agent('queue', 'available')
    failed = []
    for name, number in (('group', '9112'), ('menu', '9121'), ('queue', '9131'), ('room', '9141'), ('forward', '9101')):
        started = time.time()
        try:
            click('1004', number)
            answered('1004')
            if name == 'menu':
                time.sleep(6)
                press('1004', '1')
            if name == 'room':
                time.sleep(4)
                dial('1005', number)
            answered('1005', 30)
            talk()
        except Failed as error:
            failed.append(f'{name}: {error}')
        settle()
    check(not failed, '; '.join(failed))


@test('N4')
def first_phone_does_not_take_the_call():
    global started
    for outcome in ('busy', 'no_answer'):
        started = time.time()
        tell('1004', '/answermode manual')
        call = click('1004', '1005')
        rang('1004')
        if outcome == 'busy':
            time.sleep(2)
            tell('1004', '/hangup')
        wait(lambda: api(f'/{call}')['ended_at'], 80, 'the API never says the call ended')
        silent('1005')
        click_ended(call, outcome)
        settle()


@test('N5')
def status_stays_right():
    stop_phone('1004')
    try:
        call = click(OUTSIDE, '9111')
        answered('1005', 45)
        time.sleep(10)
        status = api(f'/{call}')['status']
        check(status == 'connected', f'the status is "{status}" during the call')
        hang_up('1005')
        click_ended(call, 'answered')
    finally:
        start_phone('1004')


# --- O. Auto dialer -------------------------------------------------------------------------------------------------

def campaign(detect_voicemail):
    """A campaign calls Outside once and connects the call to the group with 1005. Returns what OPBX kept of the call."""
    global outside_calls
    outside_calls += 1
    opbx('campaign', 'only 1005', detect_voicemail)
    rang('1005', 90), answered('1005')
    began = time.time()
    if detect_voicemail == '1':
        # The result can take 30 s and needs the call to be up.
        try:
            wait(lambda: any(call['amd_result'] for call in opbx('campaign-result', utc(started - 1))['calls']), 40, '')
        except Failed:
            pass    # O2 reports the missing result
    talk_outside('1005', max(0, began + 10 - time.time()))
    done = {}

    def completed():
        done.update(opbx('campaign-result', utc(started - 1)))
        return done['status'] == 'completed'
    wait(completed, 90, 'the campaign does not end as completed')
    check(len(done['calls']) == 1, f'the campaign made {len(done["calls"])} calls')
    return done['calls'][0]


@test('O1')
def campaign_with_one_number():
    campaign('0')


@test('O2')
def person_or_voicemail():
    result = campaign('1')['amd_result']
    check(result, 'no result of the voicemail detection is recorded')
    return f'result: {result}'


# --- R. All together ------------------------------------------------------------------------------------------------

@test('R2')
def several_calls_at_once():
    global outside_calls
    outside_calls += 1
    agent('queue', 'logged_out')
    dial('1004', '1005'), dial('1008', OUTSIDE), dial('1009', '9131')
    answered('1005'), answered('1009'), answered('1008', 40)
    time.sleep(10)
    hang_up()
    for phone in ('1004', '1005', '1008', '1009'):
        ended(phone)
    time.sleep(1)
    hears_only('1004', '5'), hears_only('1005', '4'), hears_only('1008', 'v'), hears_only('1009', 'v')
    logged('ANSWER', **{'from': '1004', 'to': '1005'}), logged('ANSWER', direction='outgoing'), logged('ANSWER', to='9131')
    queue_logged('abandoned')


@test('R3')
def two_callers_one_phone():
    dial('1004', '2001'), dial('1005', '2001')
    answered('2001')
    loser = wait(lambda: next((phone for phone in PAIR if events(phone, 'ended')), None), 40, 'neither caller was refused')
    winner = PAIR[loser == PAIR[0]]
    check(not events('2001', 'ended'), 'the call that connected was cut off')
    talk(pair=(winner, '2001'))
    logged('ANSWER'), logged('BUSY')


@test('Q1')
def web_phone():
    """Playwright drives the WebPhone in Chromium: it calls 1005 and 1005 calls it, with a tone each way (webphone.mjs)."""
    try:
        done = subprocess.run(['node', str(ROOT / 'scripts/fire-test/webphone.mjs')], capture_output=True, text=True, env={**os.environ, 'FIRE_ROOT': str(ROOT)}, timeout=240)
    except subprocess.TimeoutExpired:
        raise Failed('webphone.mjs did not finish within 240 s')
    check(done.returncode == 0, (done.stderr.strip().splitlines() or ['webphone.mjs failed'])[-1])
    return done.stdout.strip().removeprefix('PASS ')


# --- The run --------------------------------------------------------------------------------------------------------

BLOCKED = {'K1': 'no real AI assistant is set up'}
NOT_RUN = {
    **dict.fromkeys(('C1', 'D9', 'R1'), 'skipped: needs a real call to one of our phone numbers'),
    'Q2': 'done by a person',
}


ONCE = {'M3'}    # a second try would be a second paid call, and maybe a second email


def run_call(name):
    """Runs one test with real calls; a failed one gets a second try, unless it is in ONCE."""
    global started
    for attempt in (1,) if name in ONCE else (1, 2):
        started = time.time()
        try:
            note = TESTS[name]() or ''
            result = 'PASS'
        except Failed as error:
            note, result = str(error), 'FAIL'
        settle()
        if result == 'PASS':
            return result, '; '.join(filter(None, ['second try, first: ' + first if attempt == 2 else '', note]))
        first = note
    return result, note if note == first else f'{note} (first try: {first})'


def run_checks(names):
    """Runs the tests without a call."""
    done = subprocess.run(['docker', 'exec', '-u', 'www-data', 'opbx_app', 'php', 'scripts/fire-test/checks.php', *names], capture_output=True, text=True)
    lines = [json.loads(line) for line in done.stdout.splitlines() if line.startswith('{"id"')]
    return {line['id']: (line['result'], line['notes']) for line in lines}


def results_of(text):
    return dict(re.findall(r'^\| ([A-Z]\d+) ?★? \|.*\| (PASS|FAIL|BLOCKED|NOT RUN) \|[^|]*\|$', text, re.M))


def write_report(file, results, summary, previous):
    """Copies the plan and fills in the results."""
    known = dict(re.findall(r'^\| \d+ \| ([A-Z]\d+) \|.*\| ([^|]+) \|$', previous, re.M))
    clean = lambda note: ' '.join(str(note).replace(OUTSIDE, 'Outside').replace('|', '/').split())
    failed = [name for name in results if results[name][0] == 'FAIL']
    text = PLAN.read_text()
    for name, (result, note) in results.items():
        text = re.sub(rf'^(\| {name} ?★? \|.*\|) +\| +\|$', lambda row: f'{row[1]} {result} | {clean(note)} |', text, flags=re.M)
    findings = [f'| {i} | {name} | {clean(results[name][1])} | | {known.get(name, file.stem)} |' for i, name in enumerate(failed, 1)]
    text = text.replace('| | | | | |', '\n'.join(findings) or '| | None | | | |', 1)
    for label, value in summary.items():
        text = re.sub(rf'^\| {re.escape(label)} \|.*$', lambda _: f'| {label} | {value} |', text, flags=re.M)
    file.write_text(text.replace('# OPBX Fire Test\n', f'# OPBX Fire Test: run {file.stem}\n', 1))


def main(arguments):
    plan = re.findall(r'^\| ([A-Z]\d+) ?(★?) \|', PLAN.read_text(), re.M)
    wanted = [name for name, star in plan if not arguments or name in arguments or ('--quick' in arguments and star)]
    if not wanted or set(arguments) - {'--quick'} - {name for name, _ in plan}:
        sys.exit(__doc__)
    RUNS.mkdir(exist_ok=True)
    old = sorted(RUNS.glob('*.md'))
    previous = old[-1].read_text() if old else ''
    begin = time.time()
    file = RUNS / time.strftime('%Y-%m-%d-%H%M.md', time.localtime(begin))
    results, restored = {}, 'no'
    opbx('setup')
    try:
        settle()
        checks = run_checks([name for name in wanted if name not in TESTS and name not in BLOCKED and name not in NOT_RUN and name != 'R4'])
        for name in wanted:
            if name == 'R4':
                left = opbx('leftover', utc(begin))
                results[name] = ('FAIL' if any(left.values()) else 'PASS', f'left over: {left}' if any(left.values()) else '')
            elif name in TESTS:
                results[name] = run_call(name)
            elif name in BLOCKED:
                results[name] = 'BLOCKED', BLOCKED[name]
            else:
                results[name] = checks.get(name, ('NOT RUN', NOT_RUN.get(name, 'the check gave no answer')))
            print(time.strftime('%H:%M:%S'), name, *results[name], flush=True)
    finally:
        try:
            opbx('cleanup')
            restored = 'yes'
        finally:
            for name, _ in plan:
                results.setdefault(name, ('NOT RUN', ''))
            before, now = results_of(previous), {name: result for name, (result, _) in results.items()}
            broken = [n for n in now if now[n] == 'FAIL' and before.get(n) == 'PASS']
            fixed = [n for n in now if now[n] == 'PASS' and before.get(n) == 'FAIL']
            count = lambda result: sum(value == result for value in now.values())
            git = lambda *a: subprocess.run(['git', '-C', str(ROOT), *a], capture_output=True, text=True).stdout.strip()
            write_report(file, results, {
                'Date, start and end time': time.strftime('%Y-%m-%d %H:%M', time.localtime(begin)) + time.strftime(' to %H:%M'),
                'Full or quick run': 'Quick' if arguments == ['--quick'] else 'Only ' + ' '.join(arguments) if arguments else 'Full',
                'OPBX version (branch and commit)': git('branch', '--show-current') + ' ' + git('rev-parse', '--short', 'HEAD'),
                'Phones registered': 'yes: A1 passed' if now['A1'] == 'PASS' else 'see A1',
                'Tests passed / failed / blocked / not run': ' / '.join(str(count(r)) for r in ('PASS', 'FAIL', 'BLOCKED', 'NOT RUN')),
                'Calls to the outside number': outside_calls,
                'Changed since the previous run': f'newly broken: {", ".join(broken) or "none"} · newly fixed: {", ".join(fixed) or "none"}' if old else 'first run',
                'Test setup removed, settings put back': restored,
            }, previous)
            print(f'Report: {file}')


if __name__ == '__main__':
    main(sys.argv[1:])
