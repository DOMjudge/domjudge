#!/bin/bash
# Ignore unreachable code, as it is called by `make test`.
# shellcheck disable=SC2317

cd "$(dirname "${BASH_SOURCE[0]}")" || exit 1

RUNGUARD="$(realpath ../runguard)"
# Run as the first user whose name starts with $RUNUSER.
RUNUSER_PREFIX="${RUNUSER:-domjudge-run}"
RUNUSER_NAME="$(getent passwd | awk -F: -v p="$RUNUSER_PREFIX" \
	'index($1, p) == 1 { print $1; exit }')"
if [ -z "$RUNUSER_NAME" ]; then
	echo "Error: no user found with name starting with '$RUNUSER_PREFIX'." >&2
	exit 1
fi
RUNGUARD_OPTIONS="-u $RUNUSER_NAME"

# Without create_cgroups, the first runguard call would have libcgroup
# create our parent cgroup instead, but without the cpuset partition that
# create_cgroups sets up, so the tests would not test what judging uses.
if [ ! -d /sys/fs/cgroup/domjudge ]; then
	echo "Error: cgroup /sys/fs/cgroup/domjudge does not exist; run create_cgroups first." >&2
	exit 1
fi

LOG1="$(mktemp)"
LOG2="$(mktemp)"
# shellcheck disable=SC2154
META=$(mktemp -p "$judgehost_tmpdir")

# The CPUs that commands can run on, one per array element. When
# create_cgroups gives the CPUs isolated with isolcpus= exclusively to
# DOMjudge, these are only those, and runguard refuses others with -P.
mapfile -t CPUS < <(tr ',' '\n' < /sys/fs/cgroup/domjudge/cpuset.cpus.effective \
	| awk -F- '{ for (c = $1; c <= (NF == 1 ? $1 : $2); c++) print c }')

# Return whether there are at least $1 CPUs to run commands on; if not,
# note that a part of the test is skipped. Note that an isolated cpuset
# partition has no load balancing: threads only run in parallel when
# pinned to different CPUs, as ./threads does.
need_cpus() {
	[ "${#CPUS[@]}" -ge "$1" ] && return 0
	skipped="needs $1 CPUs, cgroup domjudge has ${#CPUS[@]}"
	return 1
}

fail() {
	fail=1
	msg="$1"
	echo -e "\e[31mFAIL $msg\e[0m" >&2
	return 1
}

expect_file() {
	file=$1
	token="$2"
	grep -q "$token" "$file" || fail "did not find expected '$token' in '$file', first few lines: $(head -n20 "$file")"
}

expect_meta() {
	expect_file "$META" "$1"
}

# Check that a numeric metadata value lies in [min, max). Timings are
# never exact: runguard only notices the command's exit when it wakes
# up, and after a hard time limit it waits for the command to die on a
# SIGTERM before it sends a SIGKILL. Matching an exact value would make
# the test depend on how busy the machine is.
expect_meta_between() {
	key="$1"
	min="$2"
	max="$3"
	expect_meta "^$key: " || return
	value=$(sed -n "s/^$key: //p" "$META")
	awk -v v="$value" -v lo="$min" -v hi="$max" 'BEGIN { exit !(v >= lo && v < hi) }' \
		|| fail "expected '$key' in [$min, $max), got $value"
}

expect_stdout() {
	expect_file "$LOG1" "$1"
}

expect_stderr() {
	expect_file "$LOG2" "$1"
}

not_expect_stdout() {
	token="$1"
	grep -q "$token" "$LOG1" && fail "did find unexpected '$token' in log, first few lines: $(head "$LOG1")"
}

not_expect_stderr() {
	token="$1"
	grep -q "$token" "$LOG2" && fail "did find unexpected '$token' in stderr, first few lines: $(head "$LOG2")"
}

not_expect_meta() {
	token="$1"
	grep -q "$token" "$META" && fail "did find unexpected '$token' in '$META', first few lines: $(head -n20 "$META")"
}

exec_check_success() {
	all_args_string=$(printf "%s " "$@")
	"$@" > "$LOG1" 2> "$LOG2" || fail "expected command ('$all_args_string') to succeed, first few lines of stderr: $(head "$LOG2")"
}

exec_check_fail() {
	all_args_string=$(printf "%s " "$@")
	"$@" > "$LOG1" 2> "$LOG2" && fail "expected command ('$all_args_string') to fail"
}

test_no_command() {
	exec_check_fail $RUNGUARD
	expect_stderr "no command specified"
}

test_no_sudo() {
	exec_check_fail $RUNGUARD ls
	expect_stderr "creating cgroup"
}

test_no_sudo() {
	exec_check_fail sudo $RUNGUARD ls
	expect_stderr "root privileges not dropped"
}

test_ls() {
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS ls
	expect_stdout "runguard_test.sh"
}

test_walltime_limit() {
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -t 2 sleep 1

	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -t 2 sleep 3
	expect_stderr "timelimit exceeded"
	expect_stderr "hard wall time"
}

test_cputime_limit() {
	# 2 threads, ~3s of CPU time, gives ~1.5s of wall time.
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -C 3.1 ./threads 2 3

	# Now also limiting wall time to 2s, which needs two CPUs.
	if need_cpus 2; then
		exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -C 3.1 -t 2 ./threads 2 3
	fi

	# Some failing cases. The command is killed by the RLIMIT_CPU we set to
	# the CPU-time limit rounded up, so stay a whole second below the ~3s it
	# spends: at `-C 2.9' that limit is the 3s it takes, and whether it is
	# killed comes down to which of the two gets there first.
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -C 1.9 ./threads 2 3
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -C 3.1 -t 1.4 ./threads 2 3
}

test_cputime_pinning() {
	# 2 threads, ~3s of CPU time, with one core we are out of luck...
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -C 3.1 -t 2 -P "${CPUS[0]}" ./threads 2 3
	# ...but with two cores it works.
	need_cpus 2 || return
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -C 3.1 -t 2 -P "${CPUS[0]},${CPUS[1]}" ./threads 2 3
}

test_cputime_pinning_unavailable() {
	# Pinning on an online CPU that our cgroup does not have must fail, not
	# silently run on the CPUs of the cgroup instead.
	other_cpu=$(tr ',' '\n' < /sys/devices/system/cpu/online \
		| awk -F- '{ for (c = $1; c <= (NF == 1 ? $1 : $2); c++) print c }' \
		| grep -vxF "$(printf '%s\n' "${CPUS[@]}")" | head -n 1)
	if [ -z "$other_cpu" ]; then
		skipped="cgroup domjudge has all online CPUs"
		return
	fi
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -P "$other_cpu" true
	expect_stderr "pin CPU $other_cpu is not part of cgroup CPU set"
}

test_streamsize() {
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -t 1 -s 123 yes DOMjudge
	expect_stdout "DOMjudge"
	limit=$((123*1024))
	actual=$(wc -c < "$LOG1")
	[ $limit -eq $actual ] || fail "stdout not limited to ${limit}B, but wrote ${actual}B"
}

test_streamsize_stderr() {
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -t 1 -s 42 ./fill-stderr.sh
	expect_stderr "DOMjudge"
	# Allow some bytes extra: runguard shares this stderr with the command
	# and reports the time limit, the signal that killed it and the soft
	# time limit on it. Those messages are timestamped and carry our pid,
	# so do not depend on their exact length.
	limit=$((42*1024 + 512))
	actual=$(wc -c < "$LOG2")
	[ $limit -gt $actual ] || fail "stdout not limited to ${limit}B, but wrote ${actual}B"
}

test_redir_stdout() {
	stdout=$(mktemp -p "$judgehost_tmpdir")
	chmod go+rwx "$stdout"

	# Basic test.
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -o "$stdout" echo 'foobar'
	grep -q "foobar" "$stdout" || fail "did not find expected 'foobar' in redirect stdout"

	# Verify that stdout is empty.
	actual=$(wc -c < "$LOG1")
	[ $actual -eq 0 ] || fail "stdout should be empty, but contains ${actual}B"

	# This will fail because of the timeout.
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -t 1 -s 23 -o "$stdout" yes DOMjudge
	expect_stderr "timelimit exceeded"
	expect_stderr "hard wall time"

	# Verify that stdout is empty.
	actual=$(wc -c < "$LOG1")
	[ $actual -eq 0 ] || fail "stdout should be empty, but contains ${actual}B"

	# Verify that redirected stdout has the right contents.
	grep -q "DOMjudge" "$stdout" || fail "did not find expected 'DOMjudge' in redirect stdout"
	limit=$((23*1024))
	actual=$(wc -c < "$stdout")
	[ $limit -eq $actual ] || fail "redirected stdout not limited to ${limit}B, but wrote ${actual}B"

	rm "$stdout"
}

test_redir_stderr() {
	stderr=$(mktemp -p "$judgehost_tmpdir")
	chmod go+rwx "$stderr"

	# This will fail because of the timeout.
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -t 1 -s 11 -e "$stderr" ./fill-stderr.sh
	expect_stderr "timelimit exceeded"
	expect_stderr "hard wall time"

	# Verify that actual stderr does not contain DOMjudge.
	grep -q "DOMjudge" "$LOG2" && fail "did find unexpected 'DOMjudge' in stderr"

	# Verify that redirected stdout has the right contents.
	grep -q "DOMjudge" "$stderr" || fail "did not find expected 'DOMjudge' in redirect stderr"
	limit=$((11*1024))
	actual=$(wc -c < "$stderr")
	[ $limit -eq $actual ] || fail "redirected stdout not limited to ${limit}B, but wrote ${actual}B"

	rm "$stderr"
}

test_rootdir_changedir() {
	# Prepare test directory.
	# shellcheck disable=SC2154
	almost_empty_dir="$judgehost_judgedir/runguard_tests/almost_empty"
	mkdir -p "$almost_empty_dir"/exists
	cp hello "$almost_empty_dir"/
	ln -sf /hello "$almost_empty_dir"/exists/foo

	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -r "$almost_empty_dir" ./hello
	expect_stdout "Hello DOMjudge"

	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -r "$almost_empty_dir" -d doesnotexist /hello
	expect_stderr "cannot chdir to \`doesnotexist' in chroot"

	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -r "$almost_empty_dir" -d exists /hello
	expect_stdout "Hello DOMjudge"

	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -r "$almost_empty_dir" -d exists ./foo
	expect_stdout "Hello DOMjudge"

	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -r "$almost_empty_dir" -d exists /exists/foo
	expect_stdout "Hello DOMjudge"
}

test_memsize() {
	# This is slightly over the limit as there is other stuff to be allocated as well.
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -m 1024 ./mem $((1024*1024))

	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -m 1500 ./mem $((1024*1024))
	expect_stdout "mem = 1048576"

	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -M "$META" -m $((1024*1024)) ./mem $((1024*1024*1024))
	# With memory.oom.group the kernel counts the OOM victim twice: once
	# when it picks it, and again when it kills the whole group.
	expect_meta "^oom-kills: [1-9]"
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -M "$META" -m $((1024*1024 + 10000)) ./mem $((1024*1024*1024))
	expect_stdout "mem = 1073741824"
	not_expect_meta "memory-oom-kills"
}

test_signal_mask() {
	# runguard blocks SIGCHLD for its own bookkeeping, and a signal mask
	# survives the execve(), so the command must not inherit ours.
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS grep SigBlk /proc/self/status
	expect_stdout "SigBlk:.*0000000000000000"
}

xtest_oom_score_adj() {
	# A negative oom_score_adj is inherited by the command and shields it
	# from the OOM killer, so runguard resets its own to zero first. Check
	# that it does so when it inherits one, e.g. from sshd, instead of
	# failing: that would take the judgehost down with it.
	exec_check_success sudo bash -c \
		"echo -100 > /proc/self/oom_score_adj; exec $RUNGUARD $RUNGUARD_OPTIONS -v cat /proc/self/oom_score_adj"
	expect_stdout "^0$"
	expect_stderr "resetting"
}

test_envvars() {
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS ./print_envvars.py
	expect_stdout "COUNT: 2."
	expect_stdout "PATH="
	expect_stdout "LC_CTYPE="
	not_expect_stdout "DOMjudge"

	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -E ./print_envvars.py
	expect_stdout "HOME="
	expect_stdout "USER="
	expect_stdout "SHELL="

	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -V"DOMjudgeA=A;DOMjudgeB=BB" -V"DOMjudgeC=CCC" ./print_envvars.py
	expect_stdout "COUNT: 5."
	expect_stdout "DOMjudgeA=A"
	expect_stdout "DOMjudgeB=BB"
	expect_stdout "DOMjudgeC=CCC"
	not_expect_stdout "HOME="
	not_expect_stdout "USER="
	not_expect_stdout "SHELL="
}

test_nprocs() {
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS ./forky.sh
	expect_stdout 31

	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -p 16 ./forky.sh
	expect_stdout 15
	not_expect_stdout 16
	not_expect_stdout 31
	expect_stderr "fork: retry: Resource temporarily unavailable"
}

test_leftover_procs() {
	# The left-over `sleep' must be reported as a warning and then killed,
	# not turn an otherwise successful run into an error. It must be
	# killed through cgroup.kill, without falling back to killing the
	# processes one by one.
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -v ./leftover.sh
	expect_stdout "spawned"
	expect_stderr "left-over process"
	not_expect_stderr "one by one"
}

test_walltime_kill() {
	# The command dies on the SIGTERM.
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -t 1 -M "$META" sleep 60
	expect_stderr "hard wall time"
	expect_meta_between wall-time 1.0 1.3

	# This one ignores the SIGTERM, so runguard escalates to a SIGKILL after
	# its kill delay of 0.1s.
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -t 1 -M "$META" ./ignore-sigterm.py
	expect_stdout "ignoring SIGTERM"
	expect_meta_between wall-time 1.1 1.4

	# Here only a child of the command ignores the SIGTERM. runguard must
	# SIGKILL it too, or it keeps the command's stdout open until it exits.
	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -t 1 -M "$META" ./ignore-sigterm-child.py
	expect_stdout "child ignoring SIGTERM"
	expect_meta_between wall-time 1.1 1.4
}

test_meta() {
	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -t 2 -M "$META" sleep 1
	expect_meta_between wall-time 1.0 1.3
	expect_meta 'memory-bytes: [1-9][0-9]*'
	expect_meta 'cpu-time: 0.0'
	expect_meta 'sys-time: 0.0'
	expect_meta 'time-used: wall-time'
	expect_meta 'exitcode: 0'
	expect_meta 'stdin-bytes: 0'
	expect_meta 'stdout-bytes: 0'
	expect_meta 'stderr-bytes: 0'

	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -M "$META" false
	expect_meta 'exitcode: 1'

	# shellcheck disable=SC2024
	echo "DOMjudge" | sudo $RUNGUARD $RUNGUARD_OPTIONS -t 2 -M "$META" rev > "$LOG1" 2> "$LOG2"
	expect_meta_between wall-time 0.0 0.2
	expect_meta 'stdout-bytes: 9'
	expect_stdout "egdujMOD"

	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -C 3.1 -t 1.4 -M "$META" ./threads 2 3
	expect_meta 'exitcode: 143'
	expect_meta 'signal: 14'
	# Killed at the 1.4s limit; the command dies on the SIGTERM.
	expect_meta_between wall-time 1.4 1.7
	expect_meta 'time-result: hard-timelimit'

	exec_check_success sudo $RUNGUARD $RUNGUARD_OPTIONS -C 1:5 -M "$META" ./threads 2 3
	expect_meta 'time-used: cpu-time'
	expect_meta 'time-result: soft-timelimit'
	expect_meta 'exitcode: 0'

	exec_check_fail sudo $RUNGUARD $RUNGUARD_OPTIONS -t 1 -s 3 -M "$META" ./fill-stderr.sh
	# We expect stderr-bytes to have a non-zero value.
	expect_meta 'stderr-bytes: '
	grep -q 'stderr-bytes: 0' "$META" && fail ""
	expect_meta 'output-truncated: stderr'
}

any_test_failed=0
only_func=$1
for func in $(compgen -o nosort -A function test_); do
	# Check whether the user requested to run a single function.
	if [[ -n "$only_func" && "$only_func" != "$func" ]]; then
		continue;
	fi
	fail=0
	skipped=""
	echo -n "- $func "
	$func
	if [ $fail -eq 0 ] && [ -n "$skipped" ]; then
		echo -e "\e[33m✔ (partly skipped: $skipped)\e[0m" >&2
	elif [ $fail -eq 0 ]; then
		echo -e "\e[32m✔\e[0m" >&2
	else
		echo -e "\e[31m✘\e[0m" >&2
		any_test_failed=1
	fi
done

rm -f "$LOG1" "$LOG2" "$META"

exit $any_test_failed
