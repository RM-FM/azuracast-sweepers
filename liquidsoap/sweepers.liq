let sweepers = ()
let sweepers.plans = ref([])
let sweepers.pending = ref(null)
let sweepers.reset = ref(false)
let sweepers.now = ref(fun () -> 0.)
let sweepers.duck_gain = ref(1.)
let sweepers.duck_start = ref(-1.)
let sweepers.duck_end = ref(-1.)
let sweepers.seen = ref([])
let sweepers.active = ref("")
let sweepers.current_music_token = ref("")
let sweepers.current_music_song = ref(false)
let sweepers.current_music_metadata = ref([])
let sweepers.pre_rolled = ref("")
let sweepers.pre_rolled_jingle = ref(0)
let sweepers.pre_rolled_counts = ref(true)
let sweepers.events = ref([])
let sweepers.measurements = ref([])
let sweepers.catalog = ref([])
let sweepers.attempted = ref([])
let sweepers.files = ref([])
let sweepers.retired = ref([])
let sweepers.cache_dir = ref("")
let sweepers.catalog_at = ref(-60.)
let sweepers.started = ref(false)
let sweepers.settings = ref({
    enabled=false, revision="", songs_after_jingle=0, songs_after_sweeper=0,
    count_jingle_mode=true, jingle_playlists=[]
})
let sweepers.blocked = ref([])
let sweepers.version = ref("")
let sweepers.songs_since_jingle = ref(0)
let sweepers.songs_since_sweeper = ref(0)
let sweepers.previous_song = ref(false)
let sweepers.previous_clear = ref(false)
let sweepers.counted = ref("")

# azuracast.api_call logs every request at the default level; the heartbeat runs every five seconds.
def sweepers.api_call(~timeout, endpoint, payload) =
    log(level=4, label="sweepers", "API #{endpoint} - Sending: #{payload}")
    try
        response = http.post(
            "#{settings.azuracast.api_url()}/#{endpoint}",
            headers=[
                ("Content-Type", "application/json"),
                ("User-Agent", "Liquidsoap AzuraCast"),
                ("X-Liquidsoap-Api-Key", "#{settings.azuracast.api_key()}")
            ],
            timeout=timeout,
            data=payload
        )
        if response.status_code == 200 then
            log(level=4, label="sweepers", "API #{endpoint} - Response (200): #{response}")
            "#{response}"
        else
            log(level=2, label="sweepers", "API #{endpoint} - Response (#{response.status_code}): #{response}")
            null
        end
    catch err do
        log(level=2, label="sweepers", "API #{endpoint} - Error: #{error.kind(err)} - #{error.message(err)}")
        null
    end
end

def sweepers.configure(s) =
    if s.revision == "" or s.songs_after_jingle < 0 or s.songs_after_jingle > 1000 or
        s.songs_after_sweeper < 0 or s.songs_after_sweeper > 1000 then
        error.raise(error.failure, "Invalid live sweeper settings")
    end
    if s.revision != sweepers.settings().revision then
        sweepers.settings := s
        sweepers.catalog_at := -60.
        log(label="sweepers", "Live settings applied: #{s.revision}, enabled=#{s.enabled}, songs_after_jingle=#{s.songs_after_jingle}, songs_after_sweeper=#{s.songs_after_sweeper}")
    end
end

# Must never fail station startup; invalid settings keep sweepers disabled.
def sweepers.load(~version, s) =
    sweepers.version := version
    try
        sweepers.configure(s)
    catch err do
        log(label="sweepers", "Initial settings ignored: #{error.message(err)}")
    end
end

# A prepared plan carries its own timing, so later settings changes only cancel it by disabling sweepers.
def sweepers.current(token) =
    sweepers.settings().enabled and not list.mem(token, sweepers.blocked())
end

def sweepers.stale_reason(token) =
    if list.mem(token, sweepers.blocked()) then "jingle_follows" else "disabled" end
end

# The clock, next-song and heartbeat threads update shared lists; Liquidsoap 2.4 has no atomic sections.
%ifdef atomic
def sweepers.atomic(f) = atomic(fast=true, f) end
%else
def sweepers.atomic(f) = f() end
%endif

def sweepers.event(~jingle_id=0, ~offset=0., event, token, detail, m) =
    e = {
        event=event, token=token, detail=detail,
        at=time(),
        media_id=m["media_id"], title=m["title"], artist=m["artist"],
        jingle_id=jingle_id, offset=offset
    }
    sweepers.atomic(fun () -> sweepers.events := list.prefix(128, [e, ...sweepers.events()]))
end

def sweepers.notify(~detail="", ~jingle_id=0, ~offset=0., ~metadata=[], event, token) =
    if token != "" then
        if event == "played" then
            log(label="sweepers", "Sweeper started for queue #{token}")
            if not list.assoc.mem(token, sweepers.plans()) or list.assoc(token, sweepers.plans()).counts_spacing then
                sweepers.songs_since_sweeper := 0
                sweepers.previous_clear := false
            end
        end
        sweepers.event(jingle_id=jingle_id, offset=offset, event, token, detail, metadata)
        # Once the overlay has started, the playback queue owns its request and destroys it after playback.
        if event == "release" and token != sweepers.active() and list.assoc.mem(token, sweepers.plans()) then
            request.destroy(list.assoc(token, sweepers.plans()).request)
        end
        sweepers.atomic(fun () -> sweepers.plans := list.assoc.remove(token, sweepers.plans()))
    end
end


def sweepers.is_jingle(m) =
    s = sweepers.settings()
    (s.count_jingle_mode and m["jingle_mode"] == "true") or
        list.mem(int_of_string(default=0, m["playlist_id"]), s.jingle_playlists)
end

# The spacing counters once the track starts; reason "" means it may carry a sweeper.
def sweepers.spacing(m) =
    is_jingle = sweepers.is_jingle(m)
    is_song = m["sq_id"] != "" and m["media_id"] != "" and not is_jingle
    since_jingle =
        if not is_song then 0
        elsif sweepers.previous_song() then min(1000, sweepers.songs_since_jingle() + 1)
        else sweepers.songs_since_jingle() end
    since_sweeper =
        if not is_song and not is_jingle then 0
        elsif sweepers.previous_clear() then min(1000, sweepers.songs_since_sweeper() + 1)
        else sweepers.songs_since_sweeper() end
    s = sweepers.settings()
    reason =
        if is_jingle then "jingle"
        elsif not is_song then "other"
        elsif since_jingle < s.songs_after_jingle then "after_jingle"
        elsif since_sweeper < s.songs_after_sweeper then "after_sweeper"
        else "" end
    {reason=reason, song=is_song, since_jingle=since_jingle, since_sweeper=since_sweeper}
end

def sweepers.track_reason(m) =
    sweepers.counted := m["sq_id"]
    state = sweepers.spacing(m)
    sweepers.songs_since_jingle := state.since_jingle
    sweepers.songs_since_sweeper := state.since_sweeper
    sweepers.previous_song := state.song
    sweepers.previous_clear := state.song
    state.reason
end

# A rule may ignore song spacing, but jingles and other tracks are never overlaid.
def sweepers.applies(reason, token) =
    if reason == "jingle" or reason == "other" or not list.assoc.mem(token, sweepers.plans()) then reason
    elsif list.assoc(token, sweepers.plans()).follow_spacing then reason
    else "" end
end

def sweepers.track_allowed(m) =
    sweepers.track_reason(m) == ""
end

def sweepers.next_overlay() =
    music_clock = sweepers.now()
    now = music_clock()
    list.iter(fun (entry) -> begin
        if not sweepers.current(fst(entry)) then
            sweepers.notify(detail=sweepers.stale_reason(fst(entry)), "release", fst(entry))
        end
    end, sweepers.plans())
    if azuracast.live_enabled() and sweepers.active() != "" then
        sweepers.notify("release", sweepers.active())
        sweepers.active := ""
        sweepers.pre_rolled := ""
        sweepers.pending := null
        sweepers.duck_end := -1.
        (source.fail() : source)
    elsif null.defined(sweepers.pending()) then
        p = null.get(sweepers.pending())
        if azuracast.live_enabled() or not sweepers.current(p.token) then
            sweepers.notify(
                detail=if azuracast.live_enabled() then "live" else sweepers.stale_reason(p.token) end,
                "release", p.token
            )
            sweepers.pending := null
            (source.fail() : source)
        elsif now >= p.due then
            sweepers.pending := null
            sweepers.reset := false
            if now > p.due + 0.1 then
                sweepers.notify(detail="late", "release", p.token)
                log(label="sweepers", "Late activation skipped: #{p.token}")
                (source.fail() : source)
            else
                sweepers.active := p.token
                sweepers.duck_start := now
                sweepers.duck_end := p.duck_end
                p.source
            end
        elsif sweepers.reset() then
            sweepers.reset := false
            (source.fail() : source)
        else
            null
        end
    elsif sweepers.reset() then
        sweepers.reset := false
        (source.fail() : source)
    else
        null
    end
end

let sweepers.jingles = source.dynamic(id="sweepers", self_sync=false, track_sensitive=false, sweepers.next_overlay)

# Songs are only normalized by AzuraCast's own AutoCue, so the fallback may not normalize sweepers otherwise.
def sweepers.fallback_loudness(m) =
    user_supplied = list.exists(fun (k) -> m[k] != "", ["liq_amplify", ...settings.autocue.amplify_aliases()])
    settings.azuracast.compute_autocue() and settings.autocue.preferred() == "azuracast" and
        settings.autocue.amplify_behavior() != "ignore" and not user_supplied
end

# Liquidsoap 2.5.0 can only build AutoCue's FFmpeg graph at startup (savonet/liquidsoap#5725).
# Its builds with and without the fix report the same version.
let sweepers.isolate_autocue = string.contains(prefix="2.5.0", liquidsoap.version)

# Without a cache, a slow server can take half a minute to load Liquidsoap's standard library.
let sweepers.analysis_startup = ref(60.)

def sweepers.analyze(m, filename) =
    if not sweepers.isolate_autocue then
        autocue.internal.implementation(request_metadata=m, file_metadata=m, filename)
    elsif list.exists(fun (el) -> list.mem(fst(el), settings.autocue.internal.metadata_override()), m) then
        null
    else
        cfg = settings.autocue.internal
        script = "
            settings.autocue.internal.lufs_target := #{cfg.lufs_target()}
            settings.autocue.internal.cue_in_threshold := #{cfg.cue_in_threshold()}
            settings.autocue.internal.cue_out_threshold := #{cfg.cue_out_threshold()}
            settings.autocue.internal.cross_threshold := #{cfg.cross_threshold()}
            settings.autocue.internal.max_overlap := #{cfg.max_overlap()}
            settings.autocue.internal.sustained_endings_enabled := #{cfg.sustained_endings_enabled()}
            settings.autocue.internal.sustained_endings_dropoff := #{cfg.sustained_endings_dropoff()}
            settings.autocue.internal.sustained_endings_slope := #{cfg.sustained_endings_slope()}
            settings.autocue.internal.sustained_endings_min_duration := #{cfg.sustained_endings_min_duration()}
            settings.autocue.internal.sustained_endings_threshold_limit := #{cfg.sustained_endings_threshold_limit()}
            settings.autocue.internal.ratio := #{cfg.ratio()}
            settings.autocue.internal.timeout := #{cfg.timeout()}
            result = autocue.internal.implementation(request_metadata=[], file_metadata=[], environment.get(\"SWEEPER_FILE\"))
            print(json.stringify(result))
            exit(0)
        "
        analysis_limit = max(0., cfg.timeout()) + sweepers.analysis_startup()
        # process.run's own timeout can leave the process running.
        # A custom environment replaces the inherited one, which holds Liquidsoap's cache location.
        job = process.run(env=[("SWEEPER_FILE", filename), ...environment()],
            "timeout -k 5 #{analysis_limit} #{process.quote(liquidsoap.executable)} --quiet #{process.quote(script)}")
        if job.status != "exit" or job.status.code != 0 then
            # 124 and 137 are timeout's exit codes.
            reason = if job.status.code == 124 or job.status.code == 137 then
                "stopped after #{analysis_limit} s"
            else
                "#{job.status} #{job.status.code}"
            end
            details = r/\s+/g.replace(fun (_) -> " ", string.trim(job.stderr))
            details = string.sub(start=0, length=min(300, string.length(details)), details)
            error.raise(error.failure, "AutoCue analysis failed: #{reason} #{details}")
        end
        let json.parse (result : {cue_in: float, cue_out: float, fade_in: float, fade_out: float,
            amplify?: string, start_next?: float}?) = job.stdout
        result
    end
end

# Same request as AzuraCast's own AutoCue sends after a cache miss.
def sweepers.save_autocue(cache_key, computed) =
    if cache_key != "" then
        ignore(sweepers.api_call(timeout=5., "savecache", json.stringify({cache_key=cache_key, data=computed})))
    end
end

def sweepers.compute_autocue(~station, m, filename) =
    computed = sweepers.analyze(m, filename)
    if null.defined(computed) then
        c = null.get(computed)
        start_next = c?.start_next
        loudness = if sweepers.fallback_loudness(m) then c?.amplify else null end
        values = [
            ("autocue_cue_in", "#{c.cue_in}"),
            ("autocue_cue_out", "#{c.cue_out}"),
            ("autocue_fade_out", "#{c.fade_out}"),
            ("autocue_start_next", if null.defined(start_next) then "#{null.get(start_next)}" else "" end),
            ("liq_amplify", if null.defined(loudness) then null.get(loudness) else m["liq_amplify"] end),
            ...m
        ]
        if station then
            sweepers.save_autocue(m["azuracast_cache_key"], c)
            cues = autocue.metadata(implementation="azuracast", c)
            [...list.assoc.remove("liq_amplify", cues), ...values]
        else
            values
        end
    else
        m
    end
end

# Plans may still play a retired copy until their song has started, so it outlives every queued song.
let sweepers.retire_seconds = 1800.

def sweepers.remove_copy(filename) =
    try
        file.remove(filename)
    catch _ do
        ()
    end
end

# AzuraCast deletes and reuses its temporary downloads of remote media, so plans play an own copy.
def sweepers.own_copy(filename) =
    if sweepers.cache_dir() == "" then
        dir = file.temp_dir("azuracast-sweepers-")
        sweepers.cache_dir := dir
        on_shutdown(fun () -> try file.rmdir(dir) catch _ do () end)
    end
    copy = file.temp(directory=sweepers.cache_dir(), "sweeper-", file.extension(filename))
    try
        file.copy(filename, copy)
        copy
    catch err do
        sweepers.remove_copy(copy)
        error.raise(err)
    end
end

# A file that disappeared is measured and loaded again.
def sweepers.file(jingle_id) =
    files = list.filter(fun (f) -> f.media_id == jingle_id, sweepers.files())
    if files == [] then
        ""
    elsif file.exists(list.hd(files).filename) then
        list.hd(files).filename
    else
        identity = list.hd(files).identity
        sweepers.atomic(fun () -> begin
            sweepers.files := list.filter(fun (f) -> f.identity != identity, sweepers.files())
            sweepers.measurements := list.filter(fun (m) -> m.identity != identity, sweepers.measurements())
        end)
        ""
    end
end

def sweepers.retire_files(identities) =
    now = time()
    retired = list.filter(fun (f) -> f.owned and not list.mem(f.identity, identities), sweepers.files())
    sweepers.files := list.filter(fun (f) -> list.mem(f.identity, identities), sweepers.files())
    sweepers.retired := [...list.map(fun (f) -> (now, f.filename), retired), ...sweepers.retired()]
    list.iter(fun (r) -> sweepers.remove_copy(snd(r)), list.filter(fun (r) -> now - fst(r) >= sweepers.retire_seconds, sweepers.retired()))
    sweepers.retired := list.filter(fun (r) -> now - fst(r) < sweepers.retire_seconds, sweepers.retired())
end

# Failed sweepers are retried after 1, 2, 4 … minutes, at most hourly.
def sweepers.retry_due(identity) =
    if list.assoc.mem(identity, sweepers.attempted()) then
        a = list.assoc(identity, sweepers.attempted())
        time() - a.at >= a.delay
    else
        true
    end
end

def sweepers.attempt(identity) =
    wait =
        if list.assoc.mem(identity, sweepers.attempted()) then
            min(3600., 2. * list.assoc(identity, sweepers.attempted()).delay)
        else
            60.
        end
    sweepers.attempted := [(identity, {at=time(), delay=wait}), ...list.assoc.remove(identity, sweepers.attempted())]
end

def sweepers.refresh_catalog() =
    try
        # Settings changes reset catalog_at.
        if time() - sweepers.catalog_at() >= 60. then
            sweepers.catalog_at := time()
            result = sweepers.api_call(timeout=2., "sweepers/catalog", "{}")
            if null.defined(result) then
                let json.parse (jobs : [{media_id: int, identity: string, uri: string}]) = null.get(result)
                sweepers.catalog := jobs
                identities = list.map(fun (j) -> j.identity, jobs)
                sweepers.measurements := list.filter(fun (m) -> list.mem(m.identity, identities), sweepers.measurements())
                sweepers.attempted := list.filter(fun (a) -> list.mem(fst(a), identities), sweepers.attempted())
                sweepers.retire_files(identities)
            end
        end
        missing = list.filter(fun (job) -> begin
            measured = list.exists(fun (m) -> m.identity == job.identity, sweepers.measurements())
            not measured and sweepers.retry_due(job.identity)
        end, sweepers.catalog())
        if missing != [] then
            job = list.hd(missing)
            sweepers.attempt(job.identity)
            # Only the station's cache miss would build the same graph during request.resolve.
            station = sweepers.isolate_autocue and settings.azuracast.compute_autocue() and
                settings.autocue.preferred() == "azuracast" and
                not string.contains(substring="azuracast_autocue=\"true\"", job.uri)
            r = request.create(excluded_metadata_resolvers=if station then ["autocue"] else [] end, job.uri)
            try
                # Off the playback path, so a remote download may take as long as a song's.
                if request.resolve(timeout=max(30., settings.azuracast.request_timeout()), r) then
                    resolved = request.metadata(r)
                    provided = ((resolved["liq_cue_in"] != "" or resolved["autocue_cue_in"] != "") and
                        (resolved["liq_cue_out"] != "" or resolved["autocue_cue_out"] != ""))
                    m = if provided then
                        resolved
                    else
                        sweepers.compute_autocue(station=station, resolved, request.filename(r))
                    end
                    origin = if provided or (station and m["liq_autocue"] == "azuracast") then "provided"
                        elsif m["autocue_cue_out"] != "" then "computed" else "none" end
                    owned = origin != "none" and resolved["temporary"] == "true"
                    filename = if owned then sweepers.own_copy(request.filename(r)) else request.filename(r) end
                    if origin == "computed" then
                        loudness = if sweepers.fallback_loudness(resolved) then "normalized" else "unchanged" end
                        log(label="sweepers", "AutoCue computed for sweeper #{job.media_id}: AzuraCast supplied no cue values; loudness #{loudness} like songs")
                    elsif origin == "none" then
                        log(label="sweepers", "No cue values for sweeper #{job.media_id}; it will not be used")
                    end
                    sweepers.attempted := list.assoc.remove(job.identity, sweepers.attempted())
                    sweepers.measurements := [{
                        media_id=job.media_id, identity=job.identity, source=origin,
                        autocue=if origin == "computed" then "internal" else m["liq_autocue"] end,
                        metadata={
                            liq_cue_in=m["liq_cue_in"], liq_cue_out=m["liq_cue_out"],
                            liq_cross_start_next=m["liq_cross_start_next"], liq_fade_out=m["liq_fade_out"],
                            liq_amplify=if settings.azuracast.apply_amplify() then m["liq_amplify"] else "" end,
                            liq_normalize_track_gain=m[settings.normalize_track_gain_metadata()],
                            autocue_cue_in=m["autocue_cue_in"],
                            autocue_cue_out=m["autocue_cue_out"], autocue_start_next=m["autocue_start_next"],
                            autocue_fade_out=m["autocue_fade_out"]
                        }
                    }, ...sweepers.measurements()]
                    if origin != "none" then
                        sweepers.files := [
                            {media_id=job.media_id, identity=job.identity, filename=filename, owned=owned},
                            ...sweepers.files()
                        ]
                        sweepers.retire_files(list.map(fun (j) -> j.identity, sweepers.catalog()))
                    end
                else
                    log(label="sweepers", "Sweeper #{job.media_id} could not be loaded; next attempt in #{list.assoc(job.identity, sweepers.attempted()).delay} s")
                end
            catch err do
                log(label="sweepers", "Catalogue item skipped: #{error.message(err)}")
            end
            request.destroy(r)
        end
    catch err do
        log(label="sweepers", "Catalogue refresh skipped: #{error.message(err)}")
    end
    2.
end

# Runs on its own thread, so it can wait longer than the calls on the next-song path.
def sweepers.heartbeat(~timeout=5.) =
    events = list.rev(sweepers.events())
    tokens = list.map(fst, sweepers.plans())
    try
        response = sweepers.api_call(timeout=timeout, "sweepers/heartbeat", json.stringify({
            tokens=tokens, events=events, version=sweepers.version(), revision=sweepers.settings().revision
        }))
        if null.defined(response) then
            let json.parse (result : {
                success: bool,
                settings: {
                    enabled: bool, revision: string, songs_after_jingle: int, songs_after_sweeper: int,
                    count_jingle_mode: bool, jingle_playlists: [int]
                },
                blocked: [string]
            }) = null.get(response)
            if not result.success then
                error.raise(error.failure, "Sweeper heartbeat rejected")
            end
            sweepers.configure(result.settings)
            list.iter(fun (token) -> begin
                if list.assoc.mem(token, sweepers.plans()) and not list.mem(token, sweepers.blocked()) then
                    log(label="sweepers", "Sweeper cancelled: jingle queued within the configured songs after #{token}")
                end
            end, result.blocked)
            sweepers.blocked := result.blocked
            sweepers.atomic(fun () -> sweepers.events := list.filter(fun (e) -> not list.mem(e, events), sweepers.events()))
        end
    catch err do
        log(label="sweepers", "Live settings refresh failed: #{error.message(err)}")
    end
    5.
end

let sweepers.original_next_song = azuracast.autodj_next_song

# Must match frontend/reverb.js.
let sweepers.reverb_delays = [37, 53, 67, 79, 97, 113, 131, 149, 173, 199, 227, 257, 293, 331, 373, 419]
let sweepers.reverb_decays = [
    0.203, 0.177, 0.157, 0.141, 0.121, 0.106, 0.09, 0.077, 0.063, 0.05, 0.039, 0.031, 0.022, 0.016, 0.011, 0.008
]

def sweepers.reverb(level, length, s) =
    # Pads the tail with silence; sequence() would skip a request that is not ready yet.
    padded = max_duration(length + 0.6, add(normalize=false, [s, blank()]))
    band = filter.iir.butterworth.low(frequency=3000., order=2, filter.iir.butterworth.high(frequency=250., order=2, padded))
    # comb() adds one delayed, scaled copy; FFmpeg filter graphs run on their own clock and break on Liquidsoap 2.5.
    taps = list.mapi(fun (i, ms) -> comb(
        delay=float_of_int(ms) / 1000., feedback=dB_of_lin(level * list.nth(sweepers.reverb_decays, i)), band
    ), sweepers.reverb_delays)
    add(normalize=false, [padded, ...taps, amplify(-1. * float_of_int(list.length(taps)), band)])
end

# request.once builds an unused fallback clock per request, even on successful playback.
def sweepers.once(r) =
    consumed = ref(false)
    def next() =
        if consumed() then
            null
        else
            consumed := true
            if request.resolve(r) then
                request.queue(queue=[r])
            else
                log(level=2, label="sweepers", "Unable to prepare single-use audio")
                request.destroy(r)
                null
            end
        end
    end
    source.dynamic(self_sync=false, track_sensitive=true, next)
end

# Runs right before AzuraCast sends its next song, so nothing else can reorder the queue meanwhile.
def sweepers.arrange() =
    if sweepers.settings().enabled and sweepers.counted() != "" and not azuracast.live_enabled() then
        try
            response = sweepers.api_call(timeout=2., "sweepers/arrange", json.stringify({
                counted=sweepers.counted(),
                budget=1.5,
                release_spacing=true,
                songs_since_jingle=sweepers.songs_since_jingle(),
                songs_since_sweeper=sweepers.songs_since_sweeper(),
                previous_song=sweepers.previous_song(),
                previous_clear=sweepers.previous_clear(),
                jingles=sweepers.measurements()
            }))
            if null.defined(response) then
                let json.parse (r : {moved?: string, before?: string, released?: [string]}) = null.get(response)
                released = null.get(default=[], r?.released)
                list.iter(fun (token) -> sweepers.notify("release", token), released)
                if released != [] then
                    ignore(sweepers.heartbeat(timeout=2.))
                end
                moved = null.get(default="", r?.moved)
                before = null.get(default="", r?.before)
                if moved != "" then
                    log(label="sweepers", "Song with intro moved forward: queue #{moved} now plays before #{before}")
                end
            end
        catch err do
            log(label="sweepers", "Queue arrangement skipped: #{error.message(err)}")
        end
    end
end

# Seconds until the AutoDJ needs its next song; 0 while nothing plays.
let sweepers.time_left = ref(fun () -> 0.)

# A song that loaded slowly is handed over without a sweeper if less time than this remains.
let sweepers.planning_reserve = ref(10.)

def sweepers.next_song() =
    sweepers.arrange()
    next = sweepers.original_next_song()
    if null.defined(next) then
        r = null.get(next)
        try
            loading = time()
            if sweepers.settings().enabled and request.resolve(timeout=settings.azuracast.request_timeout(), r) then
                m = request.metadata(r)
                token = m["sq_id"]
                cue_in = float_of_string(default=0., m["liq_cue_in"])
                loaded = time() - loading
                planning = token != "" and m["media_id"] != "" and not sweepers.is_jingle(m) and
                    not list.assoc.mem(token, sweepers.plans())
                # A song this slow to load means AzuraCast is overloaded; planning must not keep the AutoDJ waiting.
                slow = loaded > settings.azuracast.request_timeout() / 2.
                time_left = sweepers.time_left()
                if planning and slow and time_left() < sweepers.planning_reserve() then
                    log(label="sweepers", "No sweeper planned for queue #{token}: the song took #{string.float(decimal_places=1, loaded)} s to load and is needed right away")
                    sweepers.notify(detail="slow_song", "release", token)
                elsif planning then
                    measurements = sweepers.measurements()
                    cue_out = float_of_string(default=float_of_string(default=0., m["duration"]), m["liq_cue_out"])
                    transition = float_of_string(default=cue_out, m["liq_cross_start_next"])
                    window_end = if transition > cue_in then min(cue_out, transition) else cue_out end
                    body = json.stringify({
                        token=token,
                        media_id=m["media_id"],
                        jingles=measurements,
                        cue_in=cue_in,
                        cue_out=window_end
                    })
                    response = ref(sweepers.api_call(timeout=1., "sweepers/plan", body))
                    if not null.defined(response()) then
                        log(label="sweepers", "Retrying planning for queue #{token}")
                        response := sweepers.api_call(timeout=1., "sweepers/plan", body)
                    end
                    if null.defined(response()) then
                        let json.parse (p : {
                            token: string, jingle_id?: int, uri: string, annotations?: string, offset: float,
                            song_delay?: float, follow_spacing?: bool, counts_for_spacing?: bool,
                            duck_duration: float, gain: float, duck_gain: float, reverb?: float, length?: float
                        }) = null.get(response())
                        annotations = null.get(default="", p?.annotations)
                        cached = sweepers.file(null.get(default=0, p?.jingle_id))
                        uri = if annotations == "" then p.uri elsif cached != "" then annotations ^ cached else "" end
                        jr = request.create(resolve_metadata=false, uri)
                        ready =
                            if p.uri == "" then
                                false
                            elsif not sweepers.current(p.token) then
                                sweepers.notify(detail=sweepers.stale_reason(p.token), "release", p.token)
                                false
                            elsif uri == "" or not request.resolve(timeout=1., jr) then
                                sweepers.notify(detail="unavailable", "release", p.token)
                                false
                            else
                                true
                            end
                        if ready and sweepers.current(p.token) then
                            # Resolve during prefetch, but build the graph only after spacing and live checks.
                            filename = request.filename(jr)
                            def make_source() =
                                if not file.exists(filename) then
                                    error.raise(error.failure, "Prepared sweeper file is missing")
                                end
                                s = amplify(override=null, p.gain, sweepers.once(jr))
                                s.on_track(synchronous=true, fun (_) -> begin
                                    if sweepers.active() == p.token then
                                        sweepers.notify(
                                            jingle_id=null.get(default=0, p?.jingle_id),
                                            offset=p.offset, metadata=m, "played", p.token
                                        )
                                    else
                                        log(level=2, label="sweepers", "Inactive sweeper source started for queue #{p.token}")
                                    end
                                end)
                                reverb = null.get(default=0., p?.reverb)
                                length = null.get(default=0., p?.length)
                                if reverb > 0. and length > 0. then sweepers.reverb(reverb, length, s) else s end
                            end
                            song_delay = max(0., null.get(default=0., p?.song_delay))
                            if song_delay > 0. then
                                log(label="sweepers", "Sweeper prepared for queue #{token}: starts #{song_delay} s before the song")
                            else
                                log(label="sweepers", "Sweeper prepared for queue #{token}: starts #{p.offset} s after cue-in")
                            end
                            list.iter(fun (entry) -> sweepers.notify("release", fst(entry)), list.slice(offset=15, sweepers.plans()))
                            plan = {
                                make_source=make_source, request=jr, ready=true, offset=p.offset,
                                jingle_id=null.get(default=0, p?.jingle_id),
                                duration=p.duck_duration, duck_gain=p.duck_gain, song_delay=song_delay,
                                follow_spacing=null.get(default=true, p?.follow_spacing),
                                counts_spacing=null.get(default=true, p?.counts_for_spacing)
                            }
                            sweepers.atomic(fun () -> sweepers.plans := [(token, plan), ...list.assoc.remove(token, sweepers.plans())])
                        else
                            request.destroy(jr)
                            if ready then
                                sweepers.notify(detail=sweepers.stale_reason(p.token), "release", p.token)
                            end
                        end
                    else
                        sweepers.notify(detail="error", "release", token)
                    end
                end
            end
        catch err do
            sweepers.notify(detail="error", "release", list.assoc(default="", "sq_id", request.metadata(r)))
            log(label="sweepers", "Planning skipped: #{error.message(err)}")
        end
        r
    else
        null
    end
end

def sweepers.enable_autodj(s) =
    if not sweepers.started() then
        sweepers.started := true
        thread.run.recurrent(fast=false, sweepers.refresh_catalog)
        thread.run.recurrent(fast=false, fun () -> sweepers.heartbeat())
    end
    dynamic = request.dynamic(
        id="next_song",
        timeout=settings.azuracast.request_timeout(),
        retry_delay=10.,
        sweepers.next_song
    )
    sweepers.time_left := fun () -> source.remaining(dynamic)

# AzuraCast's Liquidsoap 2.5 runtime has wait_for_next_song, and its fallback takes no track_sensitive.
%ifdef azuracast.wait_for_next_song
    dynamic_startup = fallback(
        id = "dynamic_startup",
        [
            dynamic,
            source.available(
                blank(id = "autodj_startup_blank", duration = 120.),
                predicate.activates({azuracast.autodj_is_loading()})
            )
        ]
    )

    s = fallback(id="autodj_fallback", [dynamic_startup, s])

    ref_dynamic = ref(dynamic)
    thread.run.recurrent(delay=0.25, { azuracast.wait_for_next_song(ref_dynamic()) })
%else
    dynamic_startup = fallback(
        id = "dynamic_startup",
        track_sensitive = false,
        [
            dynamic,
            source.available(
                blank(id = "autodj_startup_blank", duration = 120.),
                predicate.activates({azuracast.autodj_is_loading()})
            )
        ]
    )

    s = fallback(id="autodj_fallback", track_sensitive = true, [dynamic_startup, s])

    dynamic.on_track(synchronous=true, fun (_) -> azuracast.autodj_is_loading := false)
    thread.run(delay=120., { azuracast.autodj_is_loading := false })
%endif

    s
end

%include "sidechain.liq"

def sweepers.arm(token, p, due) =
    try
        overlay = p.make_source()
        sweepers.pending := {source=overlay, due=due, duck_end=due + p.duration, token=token}
        sweepers.duck_gain := p.duck_gain
        true
    catch err do
        log(level=2, label="sweepers", "Overlay creation failed: #{error.message(err)}")
        sweepers.notify(detail="unavailable", "release", token)
        false
    end
end

# Arms the pre-roll sweeper planned for the incoming song to start `lead` seconds from now and returns
# its song_delay: how long after that the song has to start. 0. means no pre-roll plays here.
# Other transitions (the ad trigger's break) call this to keep the pre-roll after their own gap.
def sweepers.pre_roll(~lead=0., new) =
    token = new.metadata["sq_id"]
    planned = token != "" and list.assoc.mem(token, sweepers.plans())
    song_delay = if planned then list.assoc(token, sweepers.plans()).song_delay else 0. end
    if song_delay <= 0. or azuracast.to_live() or azuracast.live_enabled() or not sweepers.current(token) or
        null.defined(sweepers.pending()) or sweepers.jingles.is_ready() or
        sweepers.applies(sweepers.spacing(new.metadata).reason, token) != "" then
        0.
    else
        p = list.assoc(token, sweepers.plans())
        now = sweepers.now()
        started = now() + max(0., lead)
        if not sweepers.arm(token, p, started) then
            0.
        else
            sweepers.notify("release", sweepers.active())
            sweepers.active := ""
            sweepers.reset := false
            sweepers.pre_rolled := token
            sweepers.pre_rolled_jingle := p.jingle_id
            sweepers.pre_rolled_counts := p.counts_spacing
            if lead > 0. then
                log(label="sweepers", "Pre-roll sweeper for queue #{token} starts in #{lead} s; the song follows #{song_delay} s later")
            else
                log(label="sweepers", "Pre-roll sweeper started for queue #{token}; the song follows after #{song_delay} s")
            end
            song_delay
        end
    end
end

# Starts a pre-roll sweeper where the crossfade begins and delays the song by its planned song_delay.
def sweepers.transition(old, new) =
    song_delay = sweepers.pre_roll(new)
    if song_delay <= 0. then
        (azuracast.live_aware_crossfade_impl(old, new) : source)
    else
        fade_duration = settings.azuracast.default_fade()
        (add(normalize=false, [
            sequence([
                blank(duration=song_delay),
                fade.in(initial_metadata=new.metadata, duration=fade_duration, new.source)
            ]),
            fade.out(initial_metadata=old.metadata, duration=fade_duration, old.source)
        ]) : source)
    end
end

# azuracast.apply_crossfade with the pre-roll transition; tests/compat.php guards the equivalence.
def sweepers.apply_crossfade(s) =
    cross(duration=settings.azuracast.default_cross(), sweepers.transition, s)
end

def sweepers.mix(music) =
    def now() = float_of_int(clock(music.clock).ticks()) * frame.duration() end
    sweepers.now := now
    music.on_metadata(synchronous=true, fun (m) -> begin
        token = m["sq_id"]
        if token != sweepers.current_music_token() then
            if sweepers.current_music_song() then
                sweepers.event("end", sweepers.current_music_token(), "", sweepers.current_music_metadata())
            end
            sweepers.current_music_token := token
            sweepers.current_music_song := token != "" and m["media_id"] != "" and not sweepers.is_jingle(m)
            sweepers.current_music_metadata := m
        end
        if token == "" or not list.mem(token, sweepers.seen()) then
            if token != "" then
                sweepers.seen := list.prefix(64, [token, ...sweepers.seen()])
            end
            reason = sweepers.applies(sweepers.track_reason(m), token)
            pre_rolled = token != "" and token == sweepers.pre_rolled() and token == sweepers.active()
            sweepers.pre_rolled := ""
            if pre_rolled then
                # The sweeper started at the transition, so this song carries it like an overlaid one.
                if sweepers.pre_rolled_counts() then
                    sweepers.songs_since_sweeper := 0
                    sweepers.previous_clear := false
                end
                sweepers.event(jingle_id=sweepers.pre_rolled_jingle(), "start", token, "scheduled", m)
            else
                if null.defined(sweepers.pending()) then
                    sweepers.notify(detail="skipped", "release", null.get(sweepers.pending()).token)
                end
                sweepers.notify("release", sweepers.active())
                sweepers.active := ""
                sweepers.pending := null
                sweepers.reset := true
                sweepers.duck_end := -1.
                planned = list.assoc.mem(token, sweepers.plans())
                # "none": the plugin already decided when planning.
                outcome =
                    if reason != "" then reason
                    elsif not sweepers.settings().enabled then "disabled"
                    elsif not planned then (if azuracast.live_enabled() then "live" else "none" end)
                    else
                        p = list.assoc(token, sweepers.plans())
                        if not p.ready then "unavailable"
                        elsif not sweepers.current(token) then sweepers.stale_reason(token)
                        # Overlaying a pre-roll at the song start would talk over the vocals.
                        elsif p.song_delay > 0. then "pre_roll_missed"
                        else "scheduled" end
                    end
                if planned then
                    p = list.assoc(token, sweepers.plans())
                    if outcome == "scheduled" then
                        if sweepers.arm(token, p, now() + p.offset) then
                            sweepers.event(jingle_id=p.jingle_id, offset=p.offset, "start", token, outcome, m)
                        else
                            sweepers.event("start", token, "unavailable", m)
                        end
                    else
                        sweepers.event(offset=p.offset, "start", token, outcome, m)
                        if p.ready and reason != "" then
                            log(label="sweepers", "Sweeper skipped for queue #{token}: song spacing")
                        end
                        sweepers.notify(detail=outcome, "release", token)
                    end
                else
                    sweepers.event("start", token, outcome, m)
                end
            end
        end
    end)

    def blend() =
        now = now()
        if sweepers.jingles.is_ready() and now < sweepers.duck_end() then
            attack = min(1., max(0., (now - sweepers.duck_start()) / 0.15))
            release = min(1., max(0., (sweepers.duck_end() - now) / 0.15))
            (1. - sweepers.duck_gain()) * min(attack, release)
        else 0. end
    end

    mixed = sweepers.sidechain(blend=blend, music, mksafe(sweepers.jingles))
    mixed
end
