# Release notes

## 2.2.0 - Pending

### Features

- **Sweeper sequence:** let the playlists of a sweeper pool take turns, for example two
  sweepers from one playlist, then one from another. Schedules, spacing and repeat
  protection still apply; if a playlist has no fitting sweeper, another one fills in.
  Playlists outside their schedule drop out without leaving gaps or catching up later, so
  morning sweepers can take every second turn.
- **Automatic updates:** `bin/update.sh` installs the newest release unattended, for
  example from a systemd timer. It never interrupts broadcasting, confirms the version
  AzuraCast reports and says whether broadcasting needs a restart.

### Fixes

- With song matching on, listener requests and playlist rules that ignore song spacing
  no longer lose their prepared sweeper to the spacing rules.
- Setup without a terminal no longer changes the Compose override when applying it
  would interrupt broadcasting.
- A song that loads slowly, for example during AutoCue analysis on a busy server, keeps
  its sweeper as long as the AutoDJ does not need the song right away.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required** to load the updated handling of slowly loading songs.

## 2.1.4 - 2026-12-30

### Fixes

- Accept AutoCue end times rounded up to a hundredth or thousandth of a second and keep playback within the sweeper file (#33).
- Measure uncached sweepers on Liquidsoap 2.5.0 without a conflict between the playback and analysis clocks and keep the results in AzuraCast's AutoCue cache (#40).

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required** to load the updated AutoCue handling.

## 2.1.3 - 2026-12-30

### Improvements

- Reduce Liquidsoap CPU overhead on long-running stations by building audio sources only for scheduled sweepers.
- Update frontend dependencies to address security advisories.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required** to load the updated sweeper module.

## 2.1.2 - 2026-12-18

### Fixes

- Update frontend build and test dependencies to address reported security advisories.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Not required**; the Liquidsoap module and generated configuration are unchanged.

## 2.1.1 - 2026-12-10

### Fixes

- With jingle recognition on, songs separated by recognized jingles count towards the
  spacing after a sweeper, so rotations that alternate songs and jingles get sweepers
  again (#24).

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required**; the Liquidsoap module changed.
  Update as described in the README, then restart broadcasting once per station.

## 2.1.0 - 2026-12-08

### Features

- **Remote storage:** stations with media on remote storage such as S3 are supported
  (#26). Each sweeper is downloaded once in the background and played from the
  module's own copy, so preparing a song never waits for a sweeper download and
  AzuraCast is not asked to fetch sweepers again for every song. Sweepers that fail
  to load are retried with growing pauses.
- **Pre-roll after other transitions:** `sweepers.pre_roll(lead=…, new)` lets another
  plugin's transition, such as an ad break with its own gap, keep the pre-roll planned
  for the incoming song instead of dropping it.

### Fixes

- Sweepers that were planned but did not play are released in Liquidsoap, which ends
  the growing request count behind `possible request leak` warnings.
- A song that takes longer than half of AzuraCast's request timeout to load gets no
  sweeper, so it is handed over without further delay; the Playback Timeline names
  the reason.

### Improvements

- Settings warns when the station still uses earlier sweeper settings because
  Liquidsoap could not fetch the saved ones (#24). The settings fetch waits up to five
  seconds instead of two.
- Compatible with Liquidsoap 2.4.7, which current AzuraCast rolling releases use (#28).

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required**; the Liquidsoap module changed.
  Update as described in the README, then restart broadcasting once per station.

## 2.0.2 - 2026-11-10

### Fixes

- **Intro Detector 1.0.2:** songs whose vocals start immediately are recognized as having
  no intro, so sweepers no longer play over their first lines. Analyses interrupted by a
  GPU worker recovery are no longer lost.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Not required**; the Liquidsoap module is
  unchanged. Setup updates the Intro Detector to 1.0.2.
- To apply the detection fix to songs analyzed before, run per station in the detector
  directory: `docker compose exec detector intro-detector decision-diff --station <ID>`
  (dry run), then `docker compose exec detector intro-detector republish --station <ID>`.
  This needs no new GPU analysis and keeps intro values that were set manually.

## 2.0.1 - 2026-11-08

### Fixes

- **Automated installation:** setup now enables AzuraCast plugin discovery as well as
  Composer plugin mode, so the plugin loads automatically.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Not required**; the Liquidsoap module is
  unchanged. Applying the new Compose flag may recreate the web container and interrupt
  broadcasting on all stations in it; setup asks for confirmation first.

## 2.0.0 - 2026-11-07

### Features

- **Intro Detector integration:** setup offers to install the optional Intro Detector,
  also when updating to this version, and updates it together with the plugin.
- **Intro Detector page:** **Sweepers → Intro Detector** manages detection per station:
  on/off, automatic processing, skipped playlists, minimum and maximum song length,
  Runpod key, monthly budget, GPU idle timeout and EU-only analysis. It shows the status
  with live progress, costs, the Runpod balance, the GPU worker and failed songs, and
  analyzes the existing library on request. Viewing needs the station's Media
  permission, changes need Broadcasting.

### Improvements

- Success and error messages on all Sweepers pages appear as AzuraCast-style
  notifications at the top right and close on their own.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Not required**; the Liquidsoap module
  is unchanged. Run `sudo bash bin/setup.sh` to rebuild the frontend, reload PHP/worker
  processes and install or update the Intro Detector.
- An Intro Detector installed before this release is linked automatically and keeps
  its stations; each gets the Runpod key used so far, and settings are then managed on
  the new page. Its shadow mode is gone: enabled stations write intros right away, and
  intros recorded in shadow mode are written once after the update.

## 1.3.3 - 2026-11-06

### Fixes

- **Linked sweepers and jingles:** a sweeper whose linked jingle played after the last
  sweeper now waits behind every other fitting sweeper, also when it would fill the
  intro best. It is still used when no other sweeper is eligible.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Not required**; the Liquidsoap module
  is unchanged. Run `bash bin/setup.sh` to rebuild the frontend and reload PHP/worker
  processes.

## 1.3.2 - 2026-11-06

### Fixes

- **Settings:** a rejected save now shows the actual reason instead of "The session
  expired or the server could not complete the request".
- Saved playlists that were deleted or can no longer be used, for example a sweeper
  playlist that is no longer Advanced, appear as removable "Unavailable playlist"
  tags instead of silently blocking every save.
- **Linked sweepers and jingles:** a track that is in both a sweeper pool and a jingle
  playlist is linked with itself automatically, so it is no longer heard as a jingle
  right after playing as a sweeper, or the other way round. It needs a link group
  only to link it with other tracks.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Not required**; the Liquidsoap module
  is unchanged. Run `bash bin/setup.sh` to rebuild the frontend and reload PHP/worker
  processes.

## 1.3.1 - 2026-11-05

### Fixes

- **Linked sweepers and jingles:** a linked group no longer takes over the jingle
  slot. Jingles now follow the least recently heard group within their playlist's
  round, never repeat the jingle that just played while another is left, and wait
  while a linked sweeper was just heard or is coming up. Sequential, Shuffle and
  Random jingle playlists all rotate through every jingle again.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Not required**; the Liquidsoap module
  is unchanged. Run `bash bin/setup.sh` to rebuild the frontend and reload PHP/worker
  processes. Jingles held back by 1.3.0 return to their rotation automatically.

## 1.3.0 - 2026-11-04

### Features

- **Sweeper Rules:** give listener requests and songs from selected song playlists
  their own sweeper pools. Each rule has its own placement, can follow or ignore the
  station's song spacing, can choose whether its sweepers delay station sweepers, and
  can keep a minimum number of songs or minutes between its sweepers. Listener requests
  ignore station spacing and allow pre-roll by default.
- **Pre-roll:** when no sweeper fits a song's intro, a rule can play one before the
  song. It starts where the crossfade begins, and the song follows at the sweeper's
  handover; if that crossfade does not happen, the sweeper is skipped rather than
  played over the vocals.
- **Linked sweepers and jingles:** link tracks that say the same, for example
  differently produced versions. While a linked sweeper is planned or has played,
  AzuraCast's jingle rotation holds back its linked jingles; a linked jingle that
  plays counts as played for its sweepers; a linked jingle that still comes up is
  swapped for another from its playlist. Suggest Links proposes groups by title.

### Improvements

- Settings are reorganized: General keeps the station's sweeper pool, the new Sweeper
  Rules tab holds listener requests and collapsible song playlist rules, and options
  explain their effect in plain terms.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required** to load the pre-roll
  transition and per-rule song spacing in the sweeper module.
- Existing settings are kept: the selected sweeper playlists become the Default pool,
  and listener requests use it until a Listener Request pool is chosen.

## 1.2.3 - 2026-10-31

### Fixes

- Save intro edits reliably when the custom field already exists.
- Preserve AzuraCast request queues and multiline custom Liquidsoap configuration
  when loading or unloading the sweeper module.
- Preserve song track boundaries so DJ live audio can take over from AutoDJ and
  return cleanly, including while a sweeper is playing.
- Playback events and prepared sweepers recorded at the same moment from different
  Liquidsoap threads are no longer lost, so timeline entries keep their start reason
  and rotation history records every playback on Liquidsoap 2.5.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required** to load the updated module
  and mixer with preserved song track boundaries.

## 1.2.2 - 2026-10-30

### Fixes

- Sweeper reverb uses Liquidsoap's native filters and plays the full voice with its
  tail on Liquidsoap 2.4 and 2.5; it no longer cuts the end or starts reading the
  sweeper before it is due. The sound is unchanged.
- Sweepers follow the station's loudness handling: without AzuraCast AutoCue they
  keep their level instead of being normalized, manual amplification is kept, disabled
  amplification is respected and enabled ReplayGain is applied as on songs.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required** to load the new reverb
  and loudness handling.

## 1.2.1 - 2026-10-29

### Improvements

- Limit how often the same song can be replaced before keeping its next turn.
  The default is two replacements; zero allows unlimited replacements.

### Fixes

- Preserve sweeper playback confirmations and rotation history across expired
  reservations and API outages. Unconfirmed timeline entries no longer claim a
  sweeper failed to start; prefetch and cancelled reverb sources do not count as playback.
- Load Sweeper pages through AzuraCast's router and station layout without a
  dashboard reload or a hidden station page; preserve direct links and browser history.
- Stabilize waveform zoom in the Intro Manager and align its timeline, zoom,
  volume, Play/Stop and Close/Save controls with AzuraCast's visual editor.
  Intro editing uses Set Intro and No Intro instead of a numeric input or Clear.
- Retry a failed sweeper-planning request once and report persistent failures as
  planning errors. Buffered playback events retain their original timestamps;
  missing decisions no longer imply a station restart.
- Keep station state readable after root-run maintenance and show loading errors
  instead of a blank plugin page.
- The Settings restart button restarts only Liquidsoap, leaving Icecast running.
- Song matching releases sweeper reservations for prefetched songs blocked by spacing,
  so they no longer prevent a fitting queued-song move or same-playlist replacement.
  Played-sweeper repetition protection is unchanged.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required** to load reservation releases,
  planning retries and self-contained playback confirmations.

## 1.2.0 - 2026-10-28

### Features

- One setup script handles installation and updates, preserves existing Compose
  plugin settings and asks before a required container recreation interrupts broadcasting.

### Improvements

- Settings use four tabs, native half-width and full-width inputs, and removable
  playlist source tags with a checkbox dropdown and one shared save action.
- The intro-editing page is named Intro Manager.
- Saving settings no longer cancels a sweeper already prepared for an upcoming song;
  only switching sweepers off does.
- Same-playlist replacement also considers songs already played in the current
  shuffle/sequential round when none of the remaining songs fits, instead of giving up
  near the end of a round.

### Fixes

- A song counts as fitting for a move or replacement only when a sweeper is actually
  free for it: reservations the spacing rules will drop do not relax the repeat
  protection.
- Same-playlist replacement waits for AzuraCast's queue builder within the matching
  budget instead of giving up at once.
- Replacement runs on its own when queued-song moving is off.
- The timeline tells sweepers reserved for upcoming songs apart from a recent repeat.

### Update notes

- **AzuraCast Broadcast (Liquidsoap) restart: Required** when upgrading from 1.1.0,
  to load the updated prepared-sweeper handling and queue-matching request budget.
  Until then, stations keep the previous module behaviour.
- Run `bash bin/setup.sh` to rebuild the frontend and reload PHP/worker processes.
  This does not replace the required station broadcasting restart.

## 1.1.0 - 2026-10-28

### Features

- The Settings page shows the installed plugin version, checks GitHub for newer
  releases and states from their release notes whether updating needs a broadcasting
  restart. When a station must restart to load the sweeper module, a Restart
  Broadcasting button is offered to users with Broadcasting permission.
- Optional same-playlist song replacement improves sweeper matching using
  AzuraCast's native playlist order and repetition rules. Displaced songs return to
  their rotation; queued-song movement remains an independent, first-choice option.

### Improvements

- Longest-fit selection prefers eligible sweepers in the tolerance range, then falls
  back to regular rotation instead of excluding shorter fitting alternatives.
  Repeat, reservation and timing protection still apply.
- Clearer matching controls and timeline explanations, a compact tolerance field,
  and updated guidance on selection and queue behavior.
- The Playback Timeline matches AzuraCast's Song Playback Timeline: date range in the
  header (default last 24 hours, station time zone), live search, refresh button,
  page sizes and pagination. It now keeps 7 days instead of the newest 300 tracks,
  stored separately in `sweepers-history.json`; existing entries move there
  automatically.
- Settings and Intros follow AzuraCast's form and data-table layout; playlist choices
  are checkbox lists instead of multi-select boxes, and Intros offers page sizes.

### Fixes

- Stations no longer ask for a broadcasting restart after updates that only changed
  comments in the Liquidsoap module.

### Update notes

**AzuraCast Broadcast (Liquidsoap) restart: Not required** when upgrading from
1.0.1. The Liquidsoap module code is unchanged and running stations are recognized
as current. Rebuild the frontend and reload PHP/worker processes using the normal update steps.
New same-playlist replacement is off by default.

## 1.0.1 - 2026-10-28

### Features

- Listen to five seconds from a saved intro end directly per track, or scan intros
  continuously across all result pages.
- Search the library as you type, with complete pagination and an unknown/untagged
  intro filter that keeps saved zero cues distinct from missing cues.

### Improvements

- Streamlined waveform playback and intro-editing controls.
- Clearer AutoCue documentation: existing resolved cue metadata is used; internal
  analysis is only a fallback for sweepers missing cue points, not intro detection.

### Update notes

**AzuraCast Broadcast (Liquidsoap) restart: Not required** when upgrading from
1.0.0. This release changes the browser interface and media listing, not the
Liquidsoap module or generated broadcast configuration. Rebuild the frontend and
reload PHP/worker processes using the normal update steps.

## 1.0.0 - Baseline

Historical baseline: the `main` commit immediately before PR #2.

### Features

- Intro-timed sweeper overlays with voice ducking, shared rotation across scheduled
  sweeper playlists, spacing rules and playlist exclusions.
- Optional queued-song movement for better intro matching, longest-fit preference
  and reverb preview.
- Waveform intro editing, a playback timeline and live settings.

### Update notes

**AzuraCast Broadcast (Liquidsoap) restart: Required for initial installation**
to load the sweeper module into each station. Tagging an already running installation
does not itself require a restart.
