# Advanced guide

For installation, first station setup and everyday use, start with the
[README](../README.md). This guide covers technical details and less common cases.
The [Intro cue API](API.md) is documented separately.

## Installation and Compose

Keep the directory name `azuracast-sweepers` below your AzuraCast installation's
`plugins` directory. Run `bash bin/setup.sh` as a user with Docker access and write
permission to that directory and the Compose override. Frontend builds run in a
temporary `node:24-alpine` container, not in a host Node installation.

### Supported configuration

Standard AzuraCast `docker-compose.yml` and optional `docker-compose.override.yml`
files with a `web` service are supported. A missing `web` service stops setup before
building or changing files; custom service names require manual setup.

Conflicting plugin mounts, ambiguous YAML aliases/merge keys and custom
`COMPOSE_FILE` configurations stop setup with an error instead of being overwritten.
Resolve these manually, then rerun the script.

Compose `!reset` and `!override` tags in unrelated sections are preserved. Tagged
sections that setup must edit, such as `web.environment` or `web.volumes`, require
manual setup so their merge behavior is not changed.

### Override changes and backups

The script builds the frontend and creates or merges `docker-compose.override.yml`.
It adds these entries:

```yaml
services:
  web:
    environment:
      AZURACAST_PLUGIN_MODE: "true"
      COMPOSER_PLUGIN_MODE: "true"
    volumes:
      - ./plugins/azuracast-sweepers:/var/azuracast/www/plugins/azuracast-sweepers:ro
```

Existing services, comments, other environment entries and mounts (including
Moonbase AutoCue/LS-Config-Replace) are kept. The script sets `COMPOSER_PLUGIN_MODE`
to the string `"true"`; existing YAML formatting or quoting may change.
Changed existing overrides receive a backup named
`docker-compose.override.yml.sweepers-backup.*`. The candidate is validated with
Docker Compose before replacing the override.

`AZURACAST_PLUGIN_MODE` enables AzuraCast to discover plugins. `COMPOSER_PLUGIN_MODE`
also makes the web container run `composer update` with the plugins' `composer.json`
merged in, so AzuraCast can load the plugin's PHP classes. This makes the first
container start slower. Both settings are required for this plugin.

Setup does not automatically roll back an applied override after a later failure.
Keep the backup; restoring it does not itself reconfigure a running container.
If an error prints a restore command, use the exact backup path it names.

### Container lifecycle

Setup shows short progress messages instead of build and service output. On failure,
it prints the path to a private technical log in the host's temporary directory.
Successful runs remove that log. Broadcasting interruption warnings and confirmation
prompts remain visible.

- **Running and already configured:** reload PHP-FPM, restart PHP workers and
  NowPlaying, wait, then clear the route cache. Broadcasting is not restarted.
- **Running but missing the mount or environment flag:** ask before running
  `docker compose up -d --no-deps web`. This interrupts broadcasting on every
  station in that container.
- **Missing or stopped web container:** ask before starting the whole stack with
  `docker compose up -d`.

Answering no leaves the files prepared and prints the command to run later.
Noninteractive runs never recreate or start containers; when that would be needed,
they stop before changing any file. `bash bin/setup.sh --check` changes nothing and
exits with 0 when an update can be applied without interrupting broadcasting, or 3
when it needs a container recreation or start. After applying, setup waits
up to ten minutes for the PHP services and clears the route cache. It does not
enable sweepers in station settings.

### Updates and module status

The Settings page shows the installed version from the release notes, plus the
checked-out branch and commit, and checks GitHub releases every few hours.
The plugin directory is read-only inside the web container; install updates on
the host using the [README update commands](../README.md#update).

PHP/worker reloads and frontend builds are separate from broadcasting restarts.
Only a changed Liquidsoap module requires one broadcasting restart per station;
comments and blank lines do not count toward its code fingerprint. Settings
offers **Restart Broadcasting** to users with Broadcasting permission.
An older-module warning means the running station has not yet loaded the
installed module; it does not by itself mean the module is inactive. Restarting
Liquidsoap outside AzuraCast (for example with `supervisorctl`) loads the new module
but keeps the version recorded in the generated configuration, so the warning stays
until the next **Restart Broadcasting**.

Liquidsoap fetches saved settings with its heartbeat every five seconds, without a
restart. If it reports older settings for more than 30 seconds after saving, Settings
says so; see [Saved settings do not apply](#saved-settings-do-not-apply).

Run manual PHP maintenance inside the web container with
`docker compose exec -T --user azuracast web php`, not as root. The plugin keeps
state files private and assigns newly written files to the station config directory's
owner and group. The Settings restart button uses the backend-only restart endpoint
and leaves Icecast running.

> [!IMPORTANT]
> For manual updates, delete the route cache only after all PHP processes run the
> new code. Otherwise an old process can rebuild it and plugin routes stop working.
> The setup script handles this order.

## Manual installation

This is the alternative to `bin/setup.sh`, not an additional step. Commands assume
the standard `/var/azuracast` directory and `web` service. Adjust paths, service names
and Compose file selection for a custom installation. Run commands on the host
with Docker access and write permission to the installation.

### 1. Clone and build

```bash
(
  set -e
  mkdir -p /var/azuracast/plugins
  git clone --branch main https://github.com/RM-FM/azuracast-sweepers.git /var/azuracast/plugins/azuracast-sweepers
  cd /var/azuracast/plugins/azuracast-sweepers
  docker run --rm --user "$(id -u):$(id -g)" -e npm_config_cache=/tmp/npm-cache \
    -v "$PWD:/plugin" -w /plugin node:24-alpine \
    sh -c 'npm ci --include=dev --ignore-scripts && npm run build'
)
```

### 2. Merge the Compose override

If `/var/azuracast/docker-compose.override.yml` exists, back it up before editing:

```bash
cp -p /var/azuracast/docker-compose.override.yml \
  "/var/azuracast/docker-compose.override.yml.backup.$(date +%Y%m%d-%H%M%S)"
```

Add the entries from [Override changes and backups](#override-changes-and-backups)
to that file, creating it if needed. **Merge into the existing `services.web`,
`environment` and `volumes` sections; do not replace them or add duplicate keys.**
Keep all other environment variables and mounts. For example, an installation with
Moonbase LS-Config-Replace could contain:

```yaml
services:
  web:
    environment:
      AZURACAST_PLUGIN_MODE: "true"
      COMPOSER_PLUGIN_MODE: "true"
    volumes:
      - /home/cue_file/ls-config-replace:/var/azuracast/www/plugins/ls-config-replace
      - /usr/bin/cue_file:/usr/bin/cue_file
      - ./plugins/azuracast-sweepers:/var/azuracast/www/plugins/azuracast-sweepers:ro
```

The Moonbase entries are illustrative: keep your own existing paths and settings,
and do not add them if you do not use that integration.

Validate before applying:

```bash
cd /var/azuracast
docker compose config --quiet
```

**Stop and fix any reported error before continuing.**

### 3. Apply and check

**The following can recreate the web container and interrupt broadcasting on all
stations in it. Choose a suitable maintenance window.**

If AzuraCast is running:

```bash
cd /var/azuracast
docker compose up -d --no-deps web
```

If AzuraCast is stopped or not yet started, start the whole stack instead:

```bash
cd /var/azuracast
docker compose up -d
```

Allow startup to finish; the first start may take several minutes for Composer.
Inspect logs and service status:

```bash
docker compose logs --tail=120 web
docker compose exec -T web supervisorctl status php-fpm php-worker-fast php-worker-slow php-nowplaying
```

Do not continue until all four PHP services report `RUNNING`. If startup fails,
see [Troubleshooting](#troubleshooting). Then clear the route cache:

```bash
docker compose exec -T web rm -f /var/azuracast/www_tmp/app_routes.cache.php
```

Continue with [First station setup](../README.md#first-station-setup). Check the
module status; keep sweepers disabled until ready for a controlled playback test.

## Manual update

Read the [release notes](../CHANGELOG.md) first. For an already configured, running
installation, the following replaces the setup script's normal update path:

```bash
(
  set -e
  cd /var/azuracast/plugins/azuracast-sweepers
  git pull --ff-only origin main
  docker run --rm --user "$(id -u):$(id -g)" -e npm_config_cache=/tmp/npm-cache \
    -v "$PWD:/plugin" -w /plugin node:24-alpine \
    sh -c 'npm ci --include=dev --ignore-scripts && npm run build'
  cd /var/azuracast
  docker compose exec -T web supervisorctl signal USR2 php-fpm
  docker compose exec -T web supervisorctl restart php-worker-fast php-worker-slow php-nowplaying
  sleep 10
  docker compose exec -T web supervisorctl status php-fpm php-worker-fast php-worker-slow php-nowplaying
  docker compose exec -T web rm -f /var/azuracast/www_tmp/app_routes.cache.php
)
```

If any command fails, stop and resolve the error rather than running the remaining
commands individually. These PHP reloads do not restart broadcasting.

If the mount/environment is missing or release notes require Compose changes,
follow the manual merge, validation and apply steps above instead of relying only
on PHP reloads. If AzuraCast is stopped, pull and build first, then use the
[apply and check steps](#3-apply-and-check) to start it.

Finally check **Sweepers → Settings** on each station. Restart broadcasting only
when the module status or release notes require it. Settings and intro values are
preserved.

## Automatic updates

`bin/update.sh` installs the newest release on `main` without supervision. It is
meant for a systemd timer or cron job running as root (root is needed to update an
installed Intro Detector).

- It looks only at release tags on `main`; unreleased commits are never installed.
- Before changing anything it runs `bin/setup.sh --check`. If applying the release
  would recreate or start AzuraCast, it reports that and changes nothing; update in
  a terminal instead.
- Otherwise it fast-forwards the checkout to the release tag, runs the setup script
  and then asks AzuraCast inside the web container for the installed version and
  commit. It fails unless they match the release. An interrupted or failed update
  is completed on the next run.
- It never restarts broadcasting. It prints whether the releases since the previous
  version require an **AzuraCast Broadcast (Liquidsoap) restart**; restart each
  station at a suitable time from **Sweepers → Settings**.
- It refuses to run when the checkout is not on `main` or has local changes.

Install a timer (adjust the path if AzuraCast is not in `/var/azuracast`):

```bash
cat > /etc/systemd/system/azuracast-sweepers-update.service <<'UNIT'
[Unit]
Description=Install the newest AzuraCast Sweepers release
After=docker.service network-online.target
Wants=network-online.target
Requires=docker.service

[Service]
Type=oneshot
ExecStart=/bin/bash /var/azuracast/plugins/azuracast-sweepers/bin/update.sh
UNIT
cat > /etc/systemd/system/azuracast-sweepers-update.timer <<'UNIT'
[Unit]
Description=Check hourly for a new AzuraCast Sweepers release

[Timer]
OnCalendar=hourly
RandomizedDelaySec=10min
Persistent=true

[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now azuracast-sweepers-update.timer
```

Runs without a new release print nothing. Check results with
`journalctl -u azuracast-sweepers-update.service`.

## Settings reference

Main sections and their headings span the full width. Only related fields within
a section use half-width columns on larger screens and stack on smaller screens.
Inputs fill their column using the native AzuraCast sizing.

Defaults for a new installation:

| Setting | Default |
| --- | --- |
| Enable sweepers | On (keep disabled while preparing and validating a station) |
| Sweeper playlists | None (nothing plays until one is selected) |
| Songs without sweeper after a jingle / after a sweeper / before a jingle | 1 / 1 / 0 |
| Count Jingle Mode playlists | On |
| Playlist order | Shared rotation |
| Other sweepers before a repeat | 1 |
| Prefer the longest fitting sweepers | Off (tolerance 20%) |
| Move a song with an intro forward | Off (sequential playlists: off) |
| Swap with another song from same playlist | Off |
| Exclude Playlists from Sweepers | None |
| Handover margin | 0.5 s |
| Limit start delay | Off (maximum 10 s, early start 2 s) |
| Reverb on the sweeper voice | Off (intensity 25%) |
| Maximum ducking | −7 dB |
| Jingle gain | 100% |

### Playlists, spacing and rotation

- **Sweeper playlists:** select one or more Advanced playlists. A playlist with an
  AzuraCast schedule is used only during its time slots; one without a schedule is
  always used. Active playlists share one repeat rule and, unless a sequence is set,
  one rotation; a sweeper in several of them counts once. Disabled playlists are
  skipped.
- **Playlist order:** with **Shared rotation** the sweeper heard longest ago plays next,
  whatever its playlist. With **Sequence** the playlists of a pool take turns, for
  example 2 × A, then 1 × B; a playlist can have several turns. The default pool,
  listener requests and each playlist rule have their own sequence.
  - The sequence only decides the playlist. Within it, rotation, repeat protection,
    links, longest fit and timing work as usual.
  - Playlists outside their schedule are skipped, and nothing is made up for later. For
    a playlist on every second turn, such as morning sweepers, enter it on every second
    turn: `Standard, Morning, Channel, Morning` plays `Standard, Channel` the rest of
    the day. Turns of one playlist that meet because another one dropped out become one.
    Settings shows the resulting rounds.
  - When a time slot starts, the next sweeper comes from another playlist first; the
    sequence then continues at its current position.
  - Only sweepers actually heard use up a turn. Progress survives restarts and starts
    over when the sequence is changed.
  - If no sweeper of the next playlist fits or may play yet, the following one plays
    instead and both swap places. A playlist with a schedule never plays twice in a row
    that way; the song then gets no sweeper if no other one fits.
  - If a sweeper is cancelled after the one behind it was prepared, for example by a skip
    or an upcoming jingle, a scheduled playlist could follow itself. That second sweeper
    is withdrawn. The timeline names the reason; the Liquidsoap log reports it like a
    sweeper cancelled for a jingle.
  - Schedules are checked when a song is prepared, usually one or two songs ahead. The
    first sweepers after the start or end of a time slot can still follow the previous
    state.
  - **Other sweepers before a repeat** outranks the sequence. Settings warns when a
    playlist has too few sweepers for it.
- **Spacing rules:** all three rules must allow a sweeper; `0` turns a rule off.
  "Before a jingle" looks ahead in the AutoDJ queue, so its maximum is the queue length.
- **Jingles:** tracks from Jingle Mode playlists, additional jingle playlists and
  sweeper playlists never get a sweeper.
- **Excluded playlists:** tracks never get a sweeper and are never moved or replaced.
  Selecting a playlist group covers all its playlists.
- **Linked sweepers and jingles:** link tracks that say the same, for example
  differently produced versions. A link group shares one rotation: when any of its
  tracks plays, the whole group counts as just played. Sweepers rotate by the
  group's last play, and a sweeper is not chosen while a linked jingle is coming up.
  A sweeper whose linked jingle played after the last sweeper comes after every other
  fitting sweeper, ahead of the longest-fit preference, and is used only when no other
  one is eligible.
  Right before AzuraCast sends a jingle from a playlist with linked tracks, the
  plugin may swap it for another jingle from the current round of that playlist,
  in this order of preference:
  1. A jingle whose linked tracks were not heard since the playlist's last jingle
     and are not planned as the next sweeper, other than the last jingle itself;
     the least recently heard group first.
  2. A jingle held back by its group; the least recently heard group first.
  3. The last jingle again, only when nothing else is left in the round.

  AzuraCast's choice stands unless another entry ranks better, and an unlinked
  jingle keeps its place among equals. The swap returns AzuraCast's choice to the
  round, so every jingle still plays once per Shuffle or Sequential round.
  Random-order playlists choose at random among the best-ranked jingles.
  **Keep linked tracks apart** also holds a group back for this long after any of
  its tracks played; `0` keeps only the coordination above. **Suggest Links**
  proposes groups whose titles match once case, punctuation and version labels such
  as "(Dry)" or "v2" are ignored. A track that is in both a sweeper pool and a jingle
  playlist is linked with itself automatically: its plays in either role count for
  the other, without a group.
- **Other sweepers before a repeat:** if no other sweeper fits, the song gets none.
  With a single sweeper, repeats are always allowed.
- **Prefer the longest fitting sweepers:** at 20% tolerance, bodies filling 80–100%
  of the available intro are preferred, rotating by oldest actual play in that range.
  Available intro is `intro_end` minus song cue-in and handover margin. If no eligible
  sweeper is in range, regular oldest-played rotation chooses any other fitting one.
  Tolerance never bypasses timing, schedules, reservations or repetition protection.

### Song matching

**Move a song with an intro forward** exchanges the next song with the next queued
song that has a fitting intro. Jingles, excluded playlists and songs already sent
to Liquidsoap never move.

**Swap with another song from same playlist** replaces the next song with a fitting
candidate from AzuraCast's native playlist queue, respecting sequential/shuffle/random
order and repetition protection, including inherited group rules. Requests, merged
playlists/groups, excluded playlists and entries already sent to Liquidsoap are
never replaced.

Both options work independently; a queued forward move is tried first when both are
on. **Also move or swap songs from sequential playlists** applies to both options.

The displaced song returns to its existing playlist rotation slot, keeping its
weight and history; it is not appended directly to the playback queue. It may be
replaced again when encountered later. **Maximum replacements per song** defaults
to 2; 0 allows unlimited replacements. After reaching the limit, the song keeps its
next turn: neither matching option may displace it, even if no sweeper fits.
The count is per station and song across playlist memberships, persists across
restarts, and resets only when the song actually starts. Unsuccessful searches,
queue prefetch and queued-song moves do not increase the count.
Songs still open in the current round are
tried first; if none fits, consumed songs follow, longest ago first, without
reshuffling or resetting the round. Consumed means selected by AutoDJ, not
necessarily already aired.

Repetition protection is not relaxed: no eligible match or an expired matching budget
leaves the original song in place. While AzuraCast's queue builder holds its lock,
replacement retries within the budget (1.5 s with the current module, 0.5 s with
older modules) and otherwise gives up. A song counts as fitting only if a sweeper is
free for it: sweepers reserved for already fetched songs stay blocked, and such a
reservation relaxes the repeat protection only when the spacing rules will let it
play. Reservations for fetched songs blocked by spacing are released before planning
the matched song; cancelled reservations never count as playback.
Matching improves the chance of a sweeper; it does not guarantee one.
AzuraCast continues rebuilding the queue's expected times. The timeline
distinguishes moves from replacements and explains unsuccessful matches.

### Timing and sound

Normally the sweeper ends at the intro end minus the handover margin.
**Limit start delay** starts it at the configured early start instead if the normal
start would exceed the maximum delay. **Reverb** is computed live; files are unchanged.

**Allow pre-roll** lets a rule use sweepers that do not fit the intro. The sweeper
starts where the crossfade to the song begins, over the ducked outgoing song, and the
song starts up to 60 seconds later so that the handover still lands at the intro end
minus the margin. If the song starts without that crossfade, for example after a skip
or when a live DJ connects, its sweeper is dropped rather than played over the vocals.

**Song spacing** on Listener Request and playlist rules decides whether the
Spacing & Jingles rules apply to that rule's sweepers, and whether one of them
delays the next station sweeper. Listener requests ignore both by default; their
pace then comes only from the rule's songs and minutes between sweepers. Sweepers
still never play over jingles or live DJs.

Settings take effect within five seconds. A sweeper already prepared for an upcoming
song keeps its planned timing; only switching sweepers off drops it. A sweeper
already on air finishes normally.

## How playback works

AzuraCast schedules playlists and builds the playback queue. Optional matching
exchanges queued songs or replaces the next unsent song using the native playlist
rotation; it does not run a separate scheduler.

The plugin plans a sweeper when Liquidsoap fetches the next song and mixes it in
after the crossfade, before station audio processing. Pre-roll transitions delay the
incoming song; every other transition uses AzuraCast's own crossfade unchanged.
Live DJs are never overlaid.
Timing uses effective cue and crossfade metadata resolved by Liquidsoap, including
manual cue points and cached annotations. Song cue-in is taken into account.
The sweeper's handover, not its file end, must fit the intro; its tail may continue
into the song.

Each sweeper is loaded once in the background, when Liquidsoap starts and whenever
its file or cue points change; plans then play the loaded file. On remote storage such
as S3, AzuraCast downloads each sweeper once, and the module keeps its own copy in a
directory named `azuracast-sweepers-…` in Liquidsoap's temporary directory (`/tmp`
unless `TMPDIR` is set). The copy is removed 30 minutes after its sweeper changes and
the directory when Liquidsoap stops, so preparing a song never waits for a sweeper
download. A copy that disappears is loaded again. A sweeper that fails to load is
retried after 1, 2, 4 … minutes, at most hourly.

A song can take long to load, for example while AutoCue analyzes it on a busy server.
Songs are fetched well ahead, so it normally still gets its sweeper. Only if loading
took longer than half of AzuraCast's request timeout
(`settings.azuracast.request_timeout`, 20 seconds by default) and the AutoDJ needs the
song within ten seconds, for example at startup or after a short track, is it handed
over without one; the Playback Timeline shows this as a missed sweeper.

No AutoCue configuration change is needed. Resolved metadata can come from manual
settings, AzuraCast's built-in AutoCue or an external integration such as Moonbase.
Only when a **sweeper** lacks a complete cue-in/out pair does the plugin use
Liquidsoap's internal AutoCue analysis as a fallback to find cue and mix points.
This avoids timing distortions from silence or very quiet artefacts. It runs only
on sweepers, does not update AzuraCast cue fields and does not detect song
intros. Song intros still come from `intro_end`.

On Liquidsoap 2.5.0 the catalog runs uncached internal AutoCue analysis in a
short-lived Liquidsoap process to keep FFmpeg's clock separate from playback.
It uses the station's analysis thresholds and loudness target. A process that
hangs is stopped after AutoCue's own time limit plus 60 seconds. With the
station's AutoCue enabled, the result is saved to AzuraCast's AutoCue cache as
AzuraCast does for songs. Cached AutoCue and complete manual cue points need no
extra process.

A sweeper's level is corrected exactly as AzuraCast would correct it as a song:
by its amplification (manual, AutoCue or file tags) unless amplification is
disabled, plus ReplayGain when the station enables it. The fallback analysis
normalizes loudness only when the station's own AutoCue is enabled and no
amplification was set; otherwise sweepers keep their level, like songs.
**Sweeper gain** applies on top.

### Safety and diagnostics

- Unreadable settings cause the station to start with sweepers off.
- Generated configuration is checked with `liquidsoap --check`. If the module breaks
  it, the station starts without sweepers and Settings shows why.
- Runtime errors leave music playing without a sweeper.

Decisions appear under `sweepers` in the station's Liquidsoap log. The Playback
Timeline retains seven days in the station file `sweepers-history.json`, with the
last 24 hours shown by default. It records forward moves, replacements and reasons
for unsuccessful matching.
Playback confirmations carry the sweeper identity and timing independently of
the server reservation, so a temporary API outage does not lose confirmed playback
when a lease expires. Older entries without confirmation show Unconfirmed rather
than asserting that no sweeper played. Spacing follows actual Liquidsoap playback,
not the presence of a server acknowledgment.

Intro scanning stops and shows an error on audio or page-loading failures. Tracks
ending before the five-second preview finishes advance immediately.

<a id="intro-detector"></a>

## Intro Detector

The optional [Intro Detector](https://github.com/RM-FM/azuracast-intro-detector) is
a separate service; detection, its models and analysis data stay in it. The plugin
installs, updates and connects it and provides its station page.

- **Installation:** `bin/setup.sh` offers it once when no detector is installed, also on
  an update from an older plugin version; a refusal is remembered in `.detector-declined`.
  `sudo bash bin/setup.sh --detector` asks again. A detector already running on this
  server is found through its Compose project, wherever it was installed, and updated
  instead, also releases from before 1.0. A detector on another server cannot be managed
  from the plugin: answer **N** and move it to the AzuraCast server first.
  The detector release pinned in `detector.version` is cloned to
  `/opt/azuracast-intro-detector` (override with `SWEEPERS_DETECTOR_DIR`) and set
  up unattended. Every later plugin setup moves it to the pinned release and keeps
  the previous release running if that fails.
- **Network:** the detector runs as its own Compose project and joins AzuraCast's
  Docker network under the alias `intro-detector`, without publishing a port. It
  reaches AzuraCast through the configured site base URL.
- **Connection:** the detector's setup writes `.detector.json` (management API address
  and token) into this directory, readable by AzuraCast's web user only. Installing
  the detector therefore needs no `web` restart.
- **AzuraCast account:** setup creates the user `intro-detector@sweepers.invalid` with
  one role and an API key. The role starts without station permissions; enabling the
  detector for a station grants View and Media on that station, disabling revokes
  them. `azuracast_cli sweepers:detector-account --sync` aligns the grants with the
  stations the detector has enabled; setup runs it after every installation or update.
- **Permissions:** the page needs the station's Media permission to view. Changing
  settings, the Runpod key or starting work needs Broadcasting, like the sweeper
  settings. All detector settings belong to a station; there are no server-wide ones.
- **Runpod keys** are checked with Runpod, stored only by the detector and never sent
  back to the browser. Stations whose keys belong to the same Runpod account share one
  GPU worker, and each station's share of its cost counts against that station's budget.
  The page shows the number of stations on the account (not which ones), their combined
  spending this month, the account's Runpod balance and its GPU worker, with a countdown to
  the shutdown of an idle worker. Each station sets an idle timeout (1 to 60 minutes, default
  5); a shared worker waits for the longest of its stations. Runpod offers no monthly budget of
  its own. Without a key a station's songs wait; stored analyses of identical files are
  still reused at no cost.
- **Downloads:** the detector downloads songs through AzuraCast's play route. AzuraCast
  cannot serve file names containing `%` there, so for those the detector uses the
  plugin's read-only route `/api/station/{station}/sweepers/file/{media}`, which needs the
  same station Media permission.

A detector installed before the plugin managed it is linked on the next plugin setup:
it switches to the plugin's AzuraCast account, keeps its stations enabled, gives each of
them the Runpod key the detector used so far and gets station access granted. Its former AzuraCast API user is no longer
needed and can be deleted.

## Troubleshooting

If AzuraCast does not start after installation, check:

```bash
cd /var/azuracast
docker compose logs --tail=120 web
```

To disable the plugin temporarily while keeping its data:

```bash
mv /var/azuracast/plugins/azuracast-sweepers/events.php{,.disabled}
cd /var/azuracast
docker compose restart web
```

**Restarting `web` interrupts broadcasting on all stations in that container.**
Rename the file back and restart `web` to enable it again.

### Saved settings do not apply

Settings warns when the station still uses earlier sweeper settings. Liquidsoap then
fails to fetch them from the plugin, usually because AzuraCast answers too slowly.
Its log shows the cause after `Live settings refresh failed` or
`API sweepers/heartbeat`. Sweepers keep running with the earlier settings meanwhile.

### "Possible source leak" in the Liquidsoap log

Liquidsoap logs `There are currently N sources, possible source leak!` whenever the
number of active sources passes a multiple of 50. Reverb builds a short-lived chain of
filters (`comb`, `iir_filter`) for each sweeper; together with a pre-roll and the
crossfade this can pass 50 for a moment. The chain is released when the sweeper ends,
so a single warning is harmless. A real leak shows the warning again at ever higher
counts (100, 150, …) with growing memory use.

## Removal

Disable sweepers, remove the plugin's entries from the Compose override and run
`docker compose up -d`. This can recreate the web container and interrupt broadcasting;
schedule it accordingly. Stations then start without the module. Afterwards delete
the plugin directory.

The plugin creates no database tables. The `intro_end` custom field and station
files `sweepers.json` and `sweepers-history.json` remain until you delete them.

To remove the Intro Detector, stop it with `docker compose down` in
`/opt/azuracast-intro-detector`, delete that directory, `.detector.json` in the
plugin directory and the AzuraCast user `intro-detector@sweepers.invalid`. Its data
volume `azuracast-intro-detector_detector-data` holds the stored analyses.

## Development

```bash
./bin/check.sh --liquidsoap
```

Runs PHP lint and tests (run `composer install` first for the full set), frontend
tests and build, and the Liquidsoap type check in containers. CI additionally runs
`vendor/bin/phpcs` and native playback tests. Code follows AzuraCast's conventions
(PSR-12, strict types).

`tests/replacement.php` runs separately in CI's pinned AzuraCast image with an
isolated MariaDB `sweepers_test` database (`SWEEPER_TEST_DB_HOST`). It uses real
playlist repositories, duplicate prevention, queue and rotation entities with
minimal station/library fixtures. Never point integration tests at a station database.

CI tests pushes to `develop` and pull requests against AzuraCast Stable and Rolling
using the runtime extracted from each image. Both support Liquidsoap 2.4.6 and
later 2.4 releases. Rolling also tests Liquidsoap 2.5.
The fast checks (PHP lint, phpcs, unit tests, Node tests, build, setup workflow,
Liquidsoap type and spacing checks) run on every push. The slow suites run only
when their inputs change: the playback scenarios and fail-safe check for
`liquidsoap/` and the playback test files, the MariaDB replacement test for the
replacement, queue and media services. Release PRs from this repository's
`develop` to `main` reuse a successful push run for the exact head commit when
`main` is an ancestor of that commit; otherwise every suite runs, including when
the earlier run is still pending or failed. Pushes to `main` do not repeat the
suite. Other PRs run whatever their changes touch.

The daily **AzuraCast
compatibility** workflow tests `develop` against AzuraCast's rolling `latest` image
and matching `main` sources: dependencies listed in `tests/compat.php`, sidebar
markup, the Liquidsoap module and playback scenarios.

Scheduled runs skip unchanged AzuraCast commits after a passing run and retry
failures daily. Failure opens an `azuracast-compat` issue,
notifying the repository owner by email. A new upstream commit that still fails adds
a comment. A passing run closes the issue. GitHub runs the schedule from
`main` and checks the code on `develop`.
