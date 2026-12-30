settings.init.allow_root := true
%include "/azuracast/azuracast.liq"

# A stand-in for an analysis that hangs and ignores termination.
directory = file.temp_dir("sweepers-analysis-")
pid_file = path.concat(directory, "pid")
helper = path.concat(directory, "helper")
file.write(perms=0o755, data="#!/bin/sh
echo $$ > #{pid_file}
trap '' TERM
exec sleep 40
", helper)
let liquidsoap.version = "2.5.0"
let liquidsoap.executable = helper
%include "/plugin/liquidsoap/sweepers.liq"

def expect(value, message) =
    if not value then error.raise(error.failure, message) end
end

def check() =
    settings.autocue.internal.timeout := 0.
    sweepers.analysis_startup := 1.
    started = time()
    failed = try
        ignore(sweepers.analyze([], "/hanging.wav"))
        false
    catch _ do
        true
    end
    elapsed = time() - started
    pid = string.trim(file.contents(pid_file))
    # A killed process may remain as a zombie until its parent collects it.
    running = process.test("grep -q '^State:[[:space:]]*[^Z[:space:]]' /proc/#{pid}/status")
    file.rmdir(directory)
    expect(pid != "", "The analysis process must have started")
    expect(failed, "A hanging analysis must be reported as failed")
    expect(elapsed < 15., "A hanging analysis must end at its limit")
    expect(not running, "A hanging analysis process must not survive its limit")
    print("Analysis limit checks passed.")
end

def run() =
    try
        check()
        shutdown()
    catch err do
        print("Analysis limit check failed: #{error.message(err)}")
        shutdown(code=1)
    end
end
thread.run(fast=false, delay=0.1, run)
output.dummy(blank())
