#!/usr/bin/env python3
"""Render synthetic audio through the native AzuraCast request factory and mixer."""
import argparse
import json
import math
import re
from pathlib import Path
import shlex
import struct
import subprocess
import tempfile
import threading
import time
import wave
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

parser = argparse.ArgumentParser()
parser.add_argument('--liquidsoap', default='liquidsoap')
parser.add_argument('--scenario', choices=['normal', 'skip', 'live', 'live-switch', 'live-switch-idle',
                                          'live-switch-disabled', 'unavailable', 'spacing', 'playlist-spacing',
                                          'hot-enable', 'hot-disable', 'hot-pending', 'hot-change', 'hot-error',
                                          'before-jingle', 'computed-autocue', 'provided-autocue', 'station-autocue',
                                          'amplify-off', 'replaygain', 'arrange', 'reverb',
                                          'plan-retry', 'plan-lost-response', 'heartbeat-outage',
                                          'reverb-pending', 'reverb-skip', 'pre-roll', 'pre-roll-lead', 'pre-roll-removed',
                                          'independent-spacing', 'remote-media', 'slow-song', 'slow-song-ahead'], default='normal')
parser.add_argument('--runtime', type=Path, required=True)
args = parser.parse_args()
plugin = Path(__file__).resolve().parents[1]
rate = 44100
live_switch = args.scenario.startswith('live-switch')
takeover_delay = 1.6 if args.scenario == 'live-switch' else .8
spacing = args.scenario in ('spacing', 'playlist-spacing', 'independent-spacing')
uncached = args.scenario in ('computed-autocue', 'station-autocue')
autocue = uncached or args.scenario in ('provided-autocue', 'amplify-off', 'replaygain')
remote = args.scenario == 'remote-media'
slow_song = args.scenario == 'slow-song'
slow_ahead = args.scenario == 'slow-song-ahead'
short_tracks = spacing or autocue or remote or slow_song or args.scenario in ('hot-enable', 'arrange', 'heartbeat-outage')
warmup_duration = .5 if autocue else .1
pre_roll = args.scenario in ('pre-roll', 'pre-roll-lead', 'pre-roll-removed')
# The ad trigger's break: the pre-roll starts this long after the crossfade begins.
lead = 1.5 if args.scenario == 'pre-roll-lead' else 0.


def tone(path, hz, duration, silence_before=0., silence_after=0.):
    with wave.open(str(path), 'wb') as output:
        output.setparams((2, 2, rate, 0, 'NONE', 'not compressed'))
        frames = int(rate * (silence_before + duration + silence_after))
        start, end = int(rate * silence_before), int(rate * (silence_before + duration))
        output.writeframes(b''.join(struct.pack('<hh', *([int(6000 * math.sin(2 * math.pi * hz * i / rate)) if start <= i < end else 0] * 2))
                                    for i in range(frames)))


def amplitude(samples, hz, start, duration=.1):
    window = samples[int(start * rate):int((start + duration) * rate)]
    return 2 * abs(sum(x * complex(math.cos(2 * math.pi * hz * i / rate),
                                   math.sin(2 * math.pi * hz * i / rate)) for i, x in enumerate(window))) / len(window)


with tempfile.TemporaryDirectory(prefix='sweepers-playback-') as temporary:
    root = Path(temporary)
    tone(root / 'song.wav', 440, 1.2 if short_tracks else 8)
    tone(root / 'sweeper.wav', 880, .5 if short_tracks else 2)
    if pre_roll:
        tone(root / 'previous.wav', 220, 8)
        tone(root / 'pre-roll.wav', 880, 4)
    # A sweeper file with leading and trailing silence, for AutoCue measurement.
    tone(root / 'cued.wav', 660, 2, silence_before=.5, silence_after=1.)
    tone(root / 'warmup.wav', 440, 0, silence_after=warmup_duration)
    calls = []
    song_requests = 0
    warmed_up = False
    heartbeat_requests = 0
    initial_settings = dict(enabled=args.scenario not in ('hot-enable', 'live-switch-disabled'), revision='initial',
                            songs_after_jingle=1 if spacing else 0, songs_after_sweeper=1 if spacing else 0,
                            count_jingle_mode=True, jingle_playlists=[7])
    live_settings = initial_settings.copy()

    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *_):
            pass

        def do_POST(self):
            body = self.rfile.read(int(self.headers.get('Content-Length', 0)))
            calls.append((self.path, json.loads(body) if body else None, time.monotonic()))
            global song_requests, heartbeat_requests, warmed_up
            if self.path == '/nextsong' and not warmed_up:
                # Liquidsoap 2.4 may fetch twice at startup and drop the first request; it drops this one.
                warmed_up = True
                value = {'uri': f'annotate:liq_disable_autocue="true",liq_cue_in="0",liq_cue_out="{warmup_duration}":{root}/warmup.wav'}
            elif self.path == '/nextsong':
                song_requests += 1
                if pre_roll:
                    token, media_id, title, path = [('121', '10', 'Previous', root / 'previous.wav'),
                                                    ('123', '1', 'Song', root / 'song.wav')][min(song_requests, 2) - 1]
                    token = token if song_requests <= 2 else str(122 + song_requests)
                    value = {'uri': (
                        f'annotate:liq_disable_autocue="true",sq_id="{token}",media_id="{media_id}",'
                        f'liq_cue_in="0",liq_cue_out="8",title="{title}":{path}'
                    )}
                else:
                    token = str(122 + song_requests) if short_tracks else ('123' if song_requests == 1 else '124')
                    jingle = ('jingle_mode="true",' if args.scenario == 'spacing' else 'playlist_id="7",') if spacing and song_requests <= 2 else ''
                    duration = 1.2 if short_tracks else 8
                    # A song comes from slow remote storage: the first one, or the one after it.
                    media = 'remote:' if (slow_song and token == '123') or (slow_ahead and token == '124') else ''
                    value = {'uri': f'annotate:liq_disable_autocue="true",sq_id="{token}",{jingle}media_id="1",liq_cue_in="0",liq_cue_out="{duration}":{media}{root}/song.wav'}
            elif self.path == '/sweepers/catalog':
                if not (remote or autocue):
                    time.sleep(1.5)
                value = []
                if remote:
                    value = [{'media_id': 9, 'identity': 'remote',
                              'uri': f'annotate:liq_cue_in="0",liq_cue_out="0.5":remote:{root}/sweeper.wav'}]
                elif uncached:
                    cache_key = 'annotate:azuracast_cache_key="9_1":' if args.scenario == 'station-autocue' else ''
                    value = [{'media_id': 9, 'identity': 'cued', 'uri': f'{cache_key}{root}/cued.wav'}]
                elif autocue:
                    amplify = '' if args.scenario == 'replaygain' else ',liq_amplify="-3.00 dB"'
                    value = [{'media_id': 9, 'identity': 'cued', 'uri': (
                        'annotate:azuracast_autocue="true",autocue_cue_in="0.25",autocue_cue_out="2.75",'
                        f'autocue_fade_in="0.00",autocue_fade_out="0.50"{amplify}:{root}/cued.wav')}]
            elif self.path == '/sweepers/plan':
                token = json.loads(body)['token']
                if pre_roll:
                    value = dict(token=token, jingle_id=9, revision=live_settings['revision'],
                                 uri=f'annotate:liq_cue_in="0",liq_cue_out="4",title="Sweeper":{root}/pre-roll.wav'
                                 if token == '123' else '',
                                 offset=0., song_delay=3., pre_roll=True,
                                 duck_duration=4., gain=1., duck_gain=.4467)
                else:
                    value = dict(token=token, jingle_id=9, revision=live_settings['revision'],
                                 uri=f'annotate:liq_cue_in="0",liq_cue_out="{0.5 if short_tracks else 2}":{root}/sweeper.wav' if short_tracks or token == '123' or slow_ahead else '',
                                 offset=.1 if short_tracks else (3. if args.scenario in ('skip', 'hot-pending', 'hot-change', 'before-jingle', 'reverb-pending', 'reverb-skip') else 1.),
                                 duck_duration=.3 if short_tracks else 1., gain=1., duck_gain=.4467,
                                 **({'reverb': 1., 'length': 2.} if args.scenario.startswith('reverb') else {}),
                                 **({'follow_spacing': False, 'counts_for_spacing': False}
                                    if args.scenario == 'independent-spacing' and token == '125' else {}))
                if remote:
                    value.update(annotations='annotate:liq_cue_in="0",liq_cue_out="0.5":',
                                 uri=f'annotate:liq_cue_in="0",liq_cue_out="0.5":remote:{root}/sweeper.wav')
            elif self.path == '/sweepers/arrange':
                moved = args.scenario == 'arrange' and sum(path == '/sweepers/arrange' for path, _, _ in calls) == 1
                value = {'moved': '130', 'before': '125', 'released': ['999']} if moved else {'moved': '', 'before': ''}
            elif self.path == '/sweepers/heartbeat':
                heartbeat_requests += 1
                if heartbeat_requests >= 2 and args.scenario in ('hot-enable', 'hot-disable', 'hot-pending', 'hot-change'):
                    live_settings.update(enabled=args.scenario in ('hot-enable', 'hot-change'), revision='changed')
                value = {'success': True, 'settings': live_settings.copy(), 'blocked': []}
                if heartbeat_requests >= 2 and args.scenario == 'before-jingle':
                    value['blocked'] = ['123']
                if heartbeat_requests == 2 and args.scenario == 'hot-error':
                    value = {'success': False}
            else:
                value = {'success': True}
            plan_calls = [entry for entry in calls if entry[0] == '/sweepers/plan'
                          and entry[1]['token'] == json.loads(body).get('token')] if self.path == '/sweepers/plan' else []
            if args.scenario == 'plan-lost-response' and len(plan_calls) == 1:
                self.close_connection = True
                return
            failed = self.path == '/sweepers/plan' and (
                args.scenario == 'unavailable' or (args.scenario == 'plan-retry' and len(plan_calls) == 1))
            failed = failed or (args.scenario == 'heartbeat-outage' and self.path == '/sweepers/heartbeat'
                                and heartbeat_requests <= 2)
            self.send_response(503 if failed else 200)
            self.end_headers()
            try:
                self.wfile.write(json.dumps(value).encode())
            except BrokenPipeError:
                pass

    server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    script = root / 'playback.liq'
    action = {'skip': 'thread.run(delay=1.2, {music.skip()})',
              'reverb-skip': 'thread.run(delay=1.2, {music.skip()})',
              'live': 'thread.run(delay=2., {azuracast.live_enabled := true})'}.get(args.scenario, '')
    if args.scenario.startswith('hot-') or args.scenario == 'before-jingle':
        action = 'thread.run(delay=1.6, {ignore(sweepers.heartbeat())})'
    if live_switch:
        action = f'''thread.run(delay={takeover_delay}, {{live_ready := true; azuracast.live_enabled := true}})
        thread.run(delay=3.8, {{live_ready := false; azuracast.live_enabled := false}})'''
    if action:
        action = f'''action_started = ref(false)
radio.on_metadata(synchronous=true, fun (m) -> begin
    if m["sq_id"] != "" and not action_started() then
        action_started := true
        {action}
    end
end)
'''
    # Remote storage: every resolution downloads the file into a temporary copy, which takes longer than
    # planning may wait and is deleted with its request.
    remote_protocol = f'''def remote_media(~rlog:_, ~maxtime:_, arg) =
    print("REMOTE_LOAD #{{arg}}")
    thread.pause(1.5)
    download = file.temp("remote-", ".wav")
    file.copy(arg, download)
    "tmp:#{{download}}"
end
protocol.add("remote", remote_media)''' if remote or slow_song or slow_ahead else ''
    if remote:
        remote_protocol += '''
thread.run(delay=8., fun () -> begin
    list.iter(file.remove, file.ls(absolute=true, sweepers.cache_dir()))
    print("CACHE_CLEARED")
end)'''
    station = {'station-autocue': 'settings.azuracast.compute_autocue := true\nsettings.autocue.internal.lufs_target := -24.',
               'provided-autocue': 'settings.azuracast.compute_autocue := true',
               'amplify-off': 'settings.azuracast.apply_amplify := false',
               'replaygain': 'enable_replaygain_metadata()',
               'slow-song': 'settings.azuracast.request_timeout := 2.',
               'slow-song-ahead': 'settings.azuracast.request_timeout := 2.\nsweepers.planning_reserve := 2.'}.get(args.scenario, '')
    helper_environment = root / 'helper-environment'
    helper_setup = f'''environment.set("SWEEPERS_STATION", "inherited")
file.write(perms=0o755, data="#!/bin/sh
printf %s \\"$SWEEPERS_STATION\\" > {helper_environment}
exec #{{liquidsoap.executable}} \\"$@\\"
", {json.dumps(str(root / 'helper'))})
let liquidsoap.executable = {json.dumps(str(root / 'helper'))}''' if uncached else ''
    live_source = '''live_ready = ref(false)
live = source.available(sine(1320.), {live_ready()})''' if live_switch else ''
    live_fallback = '''radio_without_live = radio
ignore(radio_without_live)
radio = fallback(id="live_fallback", [live, radio])
def check_live() =
    if live.is_ready() then
        if not azuracast.to_live() then
            azuracast.to_live := true
            radio_without_live.skip()
        end
    else
        azuracast.to_live := false
    end
end
radio.on_frame(synchronous=true, check_live)''' if live_switch else ''
    if pre_roll:
        source_setup = 'settings.azuracast.default_cross := 2.'
        autodj_source = 'sweepers.enable_autodj(fallback([blank(duration=0.1)]))'
        mixer_source = 'mksafe(sweepers.mix(sweepers.apply_crossfade(radio)))'
        if args.scenario == 'pre-roll-removed':
            source_setup += f"""
thread.run.recurrent(fast=false, fun () -> begin
    if list.assoc.mem("123", sweepers.plans()) then
        file.remove({json.dumps(str(root / 'pre-roll.wav'))})
        -1.
    else
        0.05
    end
end)
"""
        if lead:
            # Mirrors the ad trigger's break: its gap first, then the pre-roll, then the song.
            source_setup += f'''
def lead_transition(old, new) =
    delay = sweepers.pre_roll(lead={lead}, new)
    fade_duration = settings.azuracast.default_fade()
    (add(normalize=false, [
        sequence([
            blank(duration={lead} + delay),
            fade.in(initial_metadata=new.metadata, duration=fade_duration, new.source)
        ]),
        fade.out(initial_metadata=old.metadata, duration=fade_duration, old.source)
    ]) : source)
end'''
            mixer_source = 'mksafe(sweepers.mix(cross(duration=settings.azuracast.default_cross(), lead_transition, radio)))'
        # The first song can start several seconds late.
        shutdown_delay = 17. + 2 * lead
        heartbeat_line = f'thread.run(delay={shutdown_delay - .4}, {{ignore(sweepers.heartbeat())}})'
        track_probe = ''
    else:
        source_setup = ''
        autodj_source = 'sweepers.enable_autodj(fallback([blank(duration=0.1)]))'
        mixer_source = 'sweepers.mix(radio)'
        # A cold Liquidsoap cache delays the AutoCue analysis by several seconds.
        shutdown_delay = 18. if remote or uncached else 7.
        if slow_ahead:
            # The second song starts after eight seconds, possibly after a late first one.
            shutdown_delay = 14.
        if spacing or args.scenario == 'hot-enable':
            # Allow for five complete tracks or a late first song after the AutoDJ startup blank.
            shutdown_delay = 12.
        heartbeat_line = f'thread.run(delay={shutdown_delay - .4}, {{ignore(sweepers.heartbeat())}})'
        track_probe = ''
    script.write_text(f'''settings.init.allow_root := true
%include {json.dumps(str(args.runtime.resolve() / 'azuracast.liq'))}
{helper_setup}
%include {json.dumps(str(plugin / 'liquidsoap/sweepers.liq'))}
{remote_protocol}
{station}
sweepers.load(version={json.dumps('test')}, {{enabled={'true' if initial_settings['enabled'] else 'false'}, revision="initial",
    songs_after_jingle={1 if spacing else 0}, songs_after_sweeper={1 if spacing else 0},
    count_jingle_mode=true, jingle_playlists=[7]}})
settings.azuracast.api_url := "http://127.0.0.1:{server.server_port}"
{source_setup}
radio = {autodj_source}
music = radio
radio = {mixer_source}
{track_probe}
{live_source}
{action}
{live_fallback}
radio.on_metadata(synchronous=true, fun (m) -> print("SONG_METADATA #{{m}}"))
output.file(%wav, {json.dumps(str(root / 'mix.wav'))}, radio)
{heartbeat_line}
thread.run(delay={shutdown_delay - .2}, {{list.iter(fun (r) -> print("ALIVE #{{request.uri(r)}}"), request.all())}})
thread.run(delay={shutdown_delay}, {{shutdown()}})
''')
    def cache_dirs():
        return set(Path(tempfile.gettempdir()).glob('azuracast-sweepers-*'))

    leftover_caches = cache_dirs()
    result = subprocess.run([*shlex.split(args.liquidsoap), str(script)], stdout=subprocess.PIPE,
                            stderr=subprocess.STDOUT, text=True, timeout=60)

    def printed(tag):
        # Liquidsoap's own log lines can share a line with the script's output.
        return re.findall(rf'{tag} ([^\n]*)', result.stdout)

    server.shutdown()
    (plugin / '.checks').mkdir(exist_ok=True)
    (plugin / '.checks' / f'playback-{args.scenario}.log').write_text(result.stdout + '\n' + repr(calls))
    if result.returncode:
        raise AssertionError(f'Liquidsoap failed; see .checks/playback-{args.scenario}.log')
    with wave.open(str(root / 'mix.wav')) as audio:
        assert audio.getframerate() == rate
        raw = audio.readframes(int(rate * (max(15., shutdown_delay) + 2 * lead)))
        samples = struct.unpack('<' + 'h' * (len(raw) // 2), raw)[::2]
    (plugin / '.checks' / f'playback-{args.scenario}.wav').write_bytes((root / 'mix.wav').read_bytes())
    if pre_roll:
        def onset(hz):
            return next((t / 100 for t in range(int(len(samples) / rate * 100) - 2) if amplitude(samples, hz, t / 100, .02) > 1500), None)
        previous, sweeper, song = onset(220), onset(880), onset(440)
        if args.scenario == 'pre-roll-removed':
            assert 'Prepared sweeper file is missing' in result.stdout
            assert previous is not None and song is not None and sweeper is None
            assert song - previous < 8.25, ('Missing pre-roll delayed the song', previous, song)
            events = [e for path, body, _ in calls if path == '/sweepers/heartbeat'
                      for e in body.get('events', []) if e['token'] == '123']
            assert any(e['event'] == 'release' and e['detail'] == 'unavailable' for e in events), events
            assert not any(e['event'] == 'played' for e in events), events
            print('Removed pre-roll released without delaying the next song.')
            raise SystemExit(0)
        assert None not in (previous, sweeper, song), ('Missing audio', previous, sweeper, song)
        assert abs(sweeper - (previous + 6. + lead)) < .25, \
            ('Pre-roll must start where the crossfade begins, after any gap', previous, sweeper)
        assert 2.8 <= song - sweeper <= 3.05, ('The song must start song_delay after its sweeper', sweeper, song)
        assert amplitude(samples, 880, song + .5) > 1500, 'The sweeper must continue over the song intro'
        assert amplitude(samples, 220, sweeper + .5) < amplitude(samples, 220, previous + 1.) * .8, \
            'The outgoing song must be ducked under the pre-roll'
        if lead:
            assert max(amplitude(samples, 880, previous + 6. + t / 10) for t in range(0, 12)) < 100, \
                'The pre-roll must not play during the gap'
            assert 'Pre-roll sweeper for queue 123 starts in 1.5 s' in result.stdout, 'Delayed pre-roll not logged'
        assert amplitude(samples, 440, song + .4) < amplitude(samples, 440, song + 2.) * .8, \
            'The song intro must stay ducked until the handover'
        tracks = printed('SONG_METADATA')
        assert not any('Sweeper' in line for line in tracks), ('Sweeper metadata reached the stream', tracks)
        tokens = [re.search(r'\("sq_id", "(\d+)"\)', line)[1] for line in tracks if '("sq_id",' in line]
        assert tokens[:2] == ['121', '123'], ('No track may be inserted between the songs', tokens)
        reported = [event for path, body, _ in calls if path == '/sweepers/heartbeat'
                    for event in body.get('events', [])]
        played = [e for e in reported if e['event'] == 'played' and e['token'] == '123']
        started = [e for e in reported if e['event'] == 'start' and e['token'] == '123']
        assert len(played) == 1 and played[0]['jingle_id'] == 9, ('Pre-roll playback not reported once', reported)
        assert len(started) == 1 and started[0]['detail'] == 'scheduled' and started[0]['jingle_id'] == 9, \
            ('Song start not reported with its sweeper', reported)
        assert 2.7 < started[0]['at'] - played[0]['at'] < 3.4, ('Events must follow the audio', played, started)
        assert not any(e['event'] == 'release' and e['token'] == '123' and e['detail'] for e in reported), reported
        print('Pre-roll rendered: the song starts after its sweeper' + (' after the gap.' if lead else ' at the crossfade.'))
        raise SystemExit(0)
    onset = next(t / 100 for t in range(500) if amplitude(samples, 440, t / 100, .02) > 3000)
    normal = amplitude(samples, 440, onset + .5)
    if args.scenario == 'live-switch-disabled':
        assert not any(path == '/sweepers/plan' for path, _, _ in calls), 'Disabled plugin planned a sweeper'
    else:
        assert any(path == '/sweepers/plan' for path, _, _ in calls), 'Native factory bypassed plugin'
    metadata = [int(re.search(r'\("sq_id", "(\d+)"\)', line)[1]) for line in printed('SONG_METADATA') if '("sq_id",' in line]
    assert (124 if spacing else 123) in metadata, 'Song metadata lost'
    # Each queued song holds at most one prepared sweeper, plus the one playing.
    alive = printed('ALIVE')
    sweeper_requests = [uri for uri in alive if 'sweeper.wav' in uri and ':remote:' not in uri]
    assert len(sweeper_requests) <= sum('song.wav' in uri for uri in alive) + 1, \
        ('Released sweeper requests must be destroyed', alive)
    reported = [event for path, body, _ in calls if path == '/sweepers/heartbeat'
                for event in body.get('events', [])]
    events = [{'event': e['event'], 'token': e['token']} for e in reported if e['event'] != 'start']
    starts = {e['token']: e['detail'] for e in reported if e['event'] == 'start'}
    releases = {e['token']: e['detail'] for e in reported if e['event'] == 'release' and e['detail']}
    assert all(set(e) == {'event', 'token', 'detail', 'at', 'media_id', 'title', 'artist',
                          'jingle_id', 'offset'} for e in reported), reported[:3]
    assert all(isinstance(e['at'], (int, float)) and 0 < e['at'] <= time.time() + 1 for e in reported), reported[:3]
    for event in reported:
        if event['event'] == 'played':
            assert event['jingle_id'] == 9 and event['media_id'] == '1', \
                ('Playback must retain its identity independently of the server lease', event)
            start = next((e for e in reported if e['event'] == 'start' and e['token'] == event['token']), None)
            assert start is not None, ('Playback confirmed without its start event', event,
                                       [(e['event'], e['token'], e['detail'], e['at']) for e in reported])
            assert start['jingle_id'] == 9 and start['offset'] == event['offset'], (start, event)
            assert event['at'] - start['at'] >= event['offset'] - .15, \
                ('Prefetch must not report playback before the scheduled start', start, event)
    assert all(body.get('version') == 'test' for path, body, _ in calls if path == '/sweepers/heartbeat'), \
        'Heartbeats must report the loaded module version'
    assert 'Queue arrangement skipped' not in result.stdout, ('Arrangement call failed', result.stdout[-2000:])
    assert not re.search(r'API sweepers/\S+ - (Sending|Response \(200\))', result.stdout), \
        'Routine plugin API calls must stay below the default log level'
    if args.scenario == 'unavailable':
        assert 'API sweepers/plan - Response (503)' in result.stdout, 'Failed plugin API call not logged'
        assert releases.get('123') == 'error', 'An exhausted planning failure must be reported explicitly'
    if args.scenario in ('unavailable', 'plan-retry', 'plan-lost-response'):
        attempts = [body for path, body, _ in calls if path == '/sweepers/plan' and body['token'] == '123']
        assert len(attempts) == 2, ('Planning retries must be bounded to one retry', len(attempts))
        assert attempts[0] == attempts[1], 'A retry must reuse the same queue token and timing'
        if args.scenario != 'unavailable':
            assert releases.get('123') != 'error', 'A recovered request must not be reported as failed'
            assert sum(e == {'event': 'played', 'token': '123'} for e in events) == 1, \
                'A recovered request must play exactly one sweeper'
    if live_switch:
        during_live = onset + takeover_delay + .5
        assert amplitude(samples, 1320, during_live) > 5000, 'Live audio missing after takeover'
        assert amplitude(samples, 440, during_live) < 50, 'AutoDJ audio continued over live'
        assert amplitude(samples, 880, during_live) < 50, 'Sweeper audio continued over live'
        assert amplitude(samples, 440, onset + 4.3) > 5000, 'AutoDJ audio missing after disconnect'
        assert amplitude(samples, 1320, onset + 4.3) < 50, 'Live audio continued after disconnect'
        if args.scenario == 'live-switch':
            assert amplitude(samples, 880, onset + 1.2) > 5000, 'Sweeper inactive before takeover'
            assert {'event': 'played', 'token': '123'} in events, 'Active sweeper playback missing'
        else:
            assert not any(e['event'] == 'played' for e in events), 'Idle or disabled sweeper counted as playback'
    elif args.scenario == 'heartbeat-outage':
        batches = [body['events'] for path, body, _ in calls if path == '/sweepers/heartbeat' and body['events']]
        assert batches, 'Buffered playback events were not delivered'
        timestamps = {}
        for batch in batches:
            for event in batch:
                key = (event['token'], event['event'], event['detail'])
                assert key not in timestamps or timestamps[key] == event['at'], 'Retry changed an event timestamp'
                timestamps[key] = event['at']
        starts_at = sorted(event['at'] for event in batches[-1] if event['event'] == 'start')
        assert len(starts_at) >= 3 and starts_at[-1] - starts_at[0] >= 2., \
            ('Buffered starts must retain distinct playback times', starts_at)
    elif remote:
        loads = printed('REMOTE_LOAD')
        assert 'CACHE_CLEARED' in result.stdout, 'Cache was not cleared'
        assert len(loads) == 2, ('A sweeper must be downloaded once and again only after its copy is gone', loads)
        played = [e['token'] for e in events if e['event'] == 'played']
        assert len(played) >= 2, ('Cached sweeper did not play', played)
        unavailable = [int(token) for token, detail in releases.items() if detail == 'unavailable']
        assert not unavailable or int(played[-1]) > max(unavailable), \
            ('A sweeper whose copy disappeared must be loaded again', played, releases)
        assert leftover_caches == cache_dirs(), 'Sweeper copies must be removed on shutdown'
        at = onset + (int(played[-1]) - metadata[0]) * 1.2 + .25
        assert amplitude(samples, 880, at) > 5000, 'Cached sweeper inaudible'
    elif slow_song:
        assert not any(path == '/sweepers/plan' and body['token'] == '123' for path, body, _ in calls), \
            'A song that loaded slowly must not wait for planning'
        assert releases.get('123') == 'slow_song', ('Slow song not reported', releases)
        assert 'No sweeper planned for queue 123: the song took' in result.stdout, 'Slow song not logged'
        assert any(e['event'] == 'played' for e in events), 'Later songs must still carry sweepers'
    elif slow_ahead:
        assert 'REMOTE_LOAD' in result.stdout, 'The next song did not load slowly'
        assert 'No sweeper planned' not in result.stdout and 'slow_song' not in releases.values(), \
            ('A slow song that is not needed yet must be planned', releases)
        assert {'event': 'played', 'token': '124'} in events, ('The slow song must carry its sweeper', events, starts)
    elif args.scenario == 'independent-spacing':
        played = {e['token'] for e in events if e['event'] == 'played'}
        assert '124' not in played, ('A rule that ignores spacing must still never overlay a jingle', played)
        assert '125' in played, ('A rule that ignores spacing must play right after a jingle', played)
        assert '126' in played, ('A sweeper that does not count must not delay the next station sweeper', played)
        assert '127' not in played, ('Station spacing must still apply after a station sweeper', played)
        for token, audible in ((124, False), (125, True), (126, True), (127, False)):
            at = onset + (token - metadata[0]) * 1.2 + .25
            assert (amplitude(samples, 880, at) > 5000) == audible, ('Unexpected sweeper audio', token)
    elif spacing:
        assert 'Sweeper skipped for queue 125: song spacing' in result.stdout, 'Spacing skip not logged'
        played = {e['token'] for e in events if e['event'] == 'played'}
        assert '124' not in played and '125' not in played, ('Jingle or immediately following song overlaid', played)
        assert '126' in played, ('Sweeper missing after one intervening song', played)
        assert '127' not in played, ('Song carrying sweeper incorrectly counted as intervening song', played)
        for token in (124, 125, 127):
            at = onset + (token - metadata[0]) * 1.2 + .25
            assert amplitude(samples, 880, at) < 50, ('Unexpected sweeper', token)
        at = onset + (126 - metadata[0]) * 1.2 + .25
        assert amplitude(samples, 880, at) > 5000, 'Allowed sweeper missing'
    elif args.scenario == 'hot-enable':
        played = {e['token'] for e in events if e['event'] == 'played'}
        assert played, 'Enabling did not activate sweepers without a restart'
        assert not played.intersection({'123', '124'}), 'Disabled startup scheduled a sweeper'
        assert max(amplitude(samples, 880, t / 10) for t in range(25, int(len(samples) / rate * 10) - 1)) > 5000, 'Enabled sweeper inaudible'
    elif args.scenario == 'hot-change':
        applied = result.stdout.find('Live settings applied: changed')
        started = result.stdout.find('Sweeper started for queue 123')
        assert 0 <= applied < started, 'A settings change must keep the prepared sweeper'
        assert {'event': 'played', 'token': '123'} in events, 'Prepared sweeper not reported as played'
        assert max(amplitude(samples, 880, onset + t / 10) for t in range(25, 50)) > 5000, 'Prepared sweeper inaudible'
    elif args.scenario in ('skip', 'reverb-skip', 'unavailable', 'hot-pending', 'before-jingle'):
        assert max(amplitude(samples, 880, t / 10) for t in range(5, 60)) < 100, 'Unexpected sweeper'
        if args.scenario in ('skip', 'reverb-skip', 'hot-pending', 'before-jingle'):
            assert {'event': 'release', 'token': '123'} in events, 'Skipped reservation not released'
            assert not any(e['event'] == 'played' for e in events), 'Cancelled plan counted as playback'
        if args.scenario == 'before-jingle':
            assert 'Sweeper cancelled: jingle queued' in result.stdout, 'Queued jingle cancellation not logged'
    elif autocue:
        assert 'cannot be unified' not in result.stdout, 'AutoCue clock conflict'
        assert 'Uncaught error' not in result.stdout, 'AutoCue worker failed'
        measured = [jingle for path, body, _ in calls if path == '/sweepers/plan' for jingle in body.get('jingles', [])]
        assert measured, ('The sweeper was never measured', result.stdout[-2000:])
        if helper_environment.exists():
            assert helper_environment.read_text() == 'inherited', 'The analysis process must inherit the environment'
        jingle = measured[-1]
        timing = jingle['metadata']
        if args.scenario == 'computed-autocue':
            assert (jingle['source'], jingle['autocue']) == ('computed', 'internal'), jingle
            # Values come from Liquidsoap's built-in AutoCue; the plugin must pass them on unchanged.
            assert 0 <= float(timing['autocue_cue_in']) <= .6, ('Implausible cue-in', timing)
            assert 2.2 <= float(timing['autocue_cue_out']) <= 3.5, ('Implausible cue-out', timing)
            assert float(timing['autocue_fade_out']) >= 0, ('Missing fade-out', timing)
            assert timing['liq_amplify'] == '', ('Songs are not normalized without station AutoCue', timing)
            assert 'AutoCue computed for sweeper 9' in result.stdout, 'Fallback not logged'
            assert 'loudness unchanged like songs' in result.stdout, 'Loudness decision not logged'
        elif args.scenario == 'station-autocue':
            assert (jingle['source'], jingle['autocue']) == ('provided', 'azuracast'), jingle
            assert 0 <= float(timing['liq_cue_in']) <= .6 and 2.2 <= float(timing['liq_cue_out']) <= 3.5, timing
            assert timing['liq_amplify'].endswith('dB'), ('Station AutoCue loudness missing', timing)
            assert float(timing['liq_amplify'].split()[0]) < -5, ('Station loudness target ignored', timing)
            saved = [body for path, body, _ in calls if path == '/savecache']
            assert len(saved) == 1 and saved[0]['cache_key'] == '9_1', ('AutoCue values must be cached once', saved)
            assert saved[0]['data']['cue_out'] == float(timing['liq_cue_out']), ('Wrong cached values', saved, timing)
            assert saved[0]['data']['amplify'] == timing['liq_amplify'], ('Wrong cached loudness', saved, timing)
            assert 'AutoCue computed' not in result.stdout, 'AzuraCast values must not be recomputed'
        else:
            assert (jingle['source'], jingle['autocue']) == ('provided', 'azuracast'), jingle
            assert (timing['autocue_cue_in'], timing['autocue_cue_out']) == ('0.25', '2.75'), timing
            amplify = '-3.00 dB' if args.scenario == 'provided-autocue' else ''
            assert timing['liq_amplify'] == amplify, ('Amplification differs from songs', timing)
            replaygain = timing['liq_normalize_track_gain']
            assert replaygain.endswith('dB') if args.scenario == 'replaygain' else replaygain == '', timing
            assert 'AutoCue computed' not in result.stdout, 'AzuraCast values must not be recomputed'
    elif args.scenario == 'arrange':
        fetches = [(path, body) for path, body, _ in calls if path in ('/sweepers/arrange', '/nextsong')]
        arranged = [body for path, body in fetches if path == '/sweepers/arrange']
        assert arranged, ('The module never asked to arrange the queue', result.stdout[-2000:])
        for index, (path, _) in enumerate(fetches):
            if path == '/sweepers/arrange':
                assert index + 1 < len(fetches) and fetches[index + 1][0] == '/nextsong', \
                    'Arrangement must run right before AzuraCast sends the next song'
        for body in arranged:
            assert int(body['counted']) in metadata, ('Counted token was never played', body)
            assert all(isinstance(body[key], int) and not isinstance(body[key], bool)
                       for key in ('songs_since_jingle', 'songs_since_sweeper')), body
            assert all(isinstance(body[key], bool) for key in ('previous_song', 'previous_clear')), body
            assert isinstance(body['jingles'], list), body
            assert body['release_spacing'] is True, body
        first_arrangement = next(i for i, (path, _, _) in enumerate(calls) if path == '/sweepers/arrange')
        next_fetch = next(i for i in range(first_arrangement + 1, len(calls)) if calls[i][0] == '/nextsong')
        assert any(path == '/sweepers/heartbeat' and
                   any(event['event'] == 'release' and event['token'] == '999' for event in body['events'])
                   for path, body, _ in calls[first_arrangement + 1:next_fetch]), \
            'Spacing-blocked reservations must be acknowledged before fetching and planning the matched song'
        assert 'Song with intro moved forward: queue 130 now plays before 125' in result.stdout, \
            'Reordering was not logged'
    elif args.scenario == 'reverb-pending':
        assert max(amplitude(samples, 880, onset + t / 10) for t in range(5, 28)) < 100, \
            'Reverb prefetch must not emit sweeper audio'
        assert max(amplitude(samples, 880, onset + t / 10) for t in range(32, 45)) > 2000, \
            'Delayed sweeper with reverb must be audible'
        assert sum(e == {'event': 'played', 'token': '123'} for e in events) == 1, \
            'Delayed reverb playback must be confirmed once'
    else:
        ducked = amplitude(samples, 440, onset + 1.4)
        assert .40 < ducked / normal < .65, (normal, ducked)
        assert amplitude(samples, 880, onset + .7) < 50, 'Sweeper started early'
        # A pure test tone partly cancels against its own reverb, so the reverb run uses a lower threshold.
        audible = 2000 if args.scenario == 'reverb' else 5000
        assert amplitude(samples, 880, onset + 1.2) > audible, 'Sweeper did not start at offset'
        assert any(e['event'] == 'played' for e in events), 'Playback acknowledgment missing'
        returned = amplitude(samples, 440, onset + 2.3)
        assert .95 < returned / normal < 1.05, (normal, returned)
        if args.scenario == 'reverb':
            def band(start, duration=.05):
                return math.sqrt(sum(amplitude(samples, hz, start, duration) ** 2 for hz in range(700, 1100, 20)))
            # The voice end shifts slightly between Liquidsoap versions; measure the tail right after it.
            voice = band(onset + 2.5)
            end = next(t / 100 for t in range(int((onset + 2.5) * 100), int((onset + 5) * 100)) if band(t / 100) < voice / 2)
            tail = band(end + .15)
            faded = band(end + 1.)
            assert tail > faded + 80, ('Reverb tail missing after the sweeper', voice, tail, faded)
            assert tail < voice / 2, ('Reverb too loud for a gentle effect', voice, tail)
            assert faded < 600, ('Reverb tail must fade out', faded)
            assert 'Sweeper started for queue 123' in result.stdout, 'Sweeper with reverb did not start'
            print(f'Reverb band levels: voice {voice:.0f}, tail {tail:.0f}, faded {faded:.0f}')
        elif args.scenario == 'live':
            assert amplitude(samples, 880, onset + 2.3) < 50, 'Live takeover did not cancel sweeper'
            assert {'event': 'release', 'token': '123'} in events, 'Live takeover did not release reservation'
        else:
            assert amplitude(samples, 880, onset + 2.5) > 5000, 'Reverb tail cut at handover'
            assert amplitude(samples, 880, onset + 3.3) < 50, 'Sweeper ran past cue-out'
        if args.scenario == 'normal':
            assert {'event': 'release', 'token': '124'} not in events, 'Empty plans must not emit release events'
            assert 'Sweeper prepared for queue 123' in result.stdout, 'Prepared sweeper not logged'
            assert 'Sweeper started for queue 123' in result.stdout, 'Started sweeper not logged'
    if args.scenario.startswith('reverb'):
        assert 'Inactive sweeper source started' not in result.stdout, 'Reverb must not read the sweeper before it is due'
    if args.scenario == 'hot-error':
        assert 'Live settings refresh failed:' in result.stdout, 'Invalid heartbeat was not reported'
        assert 'Live settings applied: changed' not in result.stdout, 'Invalid heartbeat changed settings'
        assert sum(e == {'event': 'played', 'token': '123'} for e in events) >= 2, 'Unacknowledged event was not retried'
    elif args.scenario.startswith('hot-'):
        assert 'Live settings applied: changed' in result.stdout, 'Heartbeat did not apply live settings'
    if spacing:
        independent = args.scenario == 'independent-spacing'
        assert [starts.get(t) for t in ('123', '124', '125', '126', '127')] == \
            ['jingle', 'jingle', 'scheduled' if independent else 'after_jingle', 'scheduled', 'after_sweeper'], \
            ('Track start reasons', starts)
    if args.scenario == 'normal':
        assert starts.get('123') == 'scheduled', ('Track start reasons', starts)
    if args.scenario == 'unavailable':
        assert starts.get('123') == 'none', ('Without a plan the plugin''s planning reason applies', starts)
    if args.scenario in ('skip', 'before-jingle'):
        expected = 'skipped' if args.scenario == 'skip' else 'jingle_follows'
        assert releases.get('123') == expected, ('Release reason', releases)
    print(f'Native playback passed: {args.scenario}, onset={onset:.2f}s.')
