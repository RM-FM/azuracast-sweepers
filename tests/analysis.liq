settings.init.allow_root := true
%include "/azuracast/azuracast.liq"

# A stand-in for an analysis that fails, or hangs and ignores termination.
directory = file.temp_dir("sweepers-analysis-")
pid_file = path.concat(directory, "pid")
helper = path.concat(directory, "helper")
file.write(perms=0o755, data="#!/bin/sh
if [ \"$SWEEPER_FILE\" = /broken.wav ]; then
    printf 'Unreadable\\n  input' >&2
    exit 3
fi
echo $$ > #{pid_file}
trap '' TERM
exec sleep 40
", helper)
let liquidsoap.version = "2.5.0+git@test"
let liquidsoap.executable = helper
%include "/plugin/liquidsoap/sweepers.liq"

def expect(value, message) =
    if not value then error.raise(error.failure, message) end
end

def failure(filename) =
    try
        ignore(sweepers.analyze([], filename))
        ""
    catch err do
        error.message(err)
    end
end

def check() =
    settings.autocue.internal.timeout := 0.
    sweepers.analysis_startup := 1.
    broken = failure("/broken.wav")
    started = time()
    hanging = failure("/hanging.wav")
    elapsed = time() - started
    pid = string.trim(file.contents(pid_file))
    # A killed process may remain as a zombie until its parent collects it.
    running = process.test("grep -q '^State:[[:space:]]*[^Z[:space:]]' /proc/#{pid}/status")
    file.rmdir(directory)
    expect(pid != "", "The analysis process must have started")
    expect(broken == "AutoCue analysis failed: exit 3 Unreadable input", "A failed analysis must report its cause: #{broken}")
    expect(string.contains(substring="stopped after 1.", hanging), "A hanging analysis must be reported as stopped: #{hanging}")
    expect(elapsed < 15., "A hanging analysis must end at its limit")
    expect(not running, "A hanging analysis process must not survive its limit")
    print("Analysis failure checks passed.")
end

def run() =
    try
        check()
        shutdown()
    catch err do
        print("Analysis failure check failed: #{error.message(err)}")
        shutdown(code=1)
    end
end
thread.run(fast=false, delay=0.1, run)
output.dummy(blank())
