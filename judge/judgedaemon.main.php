<?php declare(strict_types=1);
/**
 * Requests a batch of judge tasks the domserver, executes them and reports
 * the results back to the domserver.
 *
 * Part of the DOMjudge Programming Contest Jury System and licensed
 * under the GNU GPL. See README and COPYING for details.
 */

namespace DOMjudge;

use CurlHandle;

if (isset($_SERVER['REMOTE_ADDR'])) {
    die("Commandline use only");
}

require(ETCDIR . '/judgehost-config.php');
require(LIBDIR . '/lib.misc.php');

define('DONT_CARE', new class {});

// phpcs:ignore
enum Verdict
{
    case CORRECT;
    case COMPILER_ERROR;
    case TIMELIMIT;
    case RUN_ERROR;
    case NO_OUTPUT;
    case WRONG_ANSWER;
    case OUTPUT_LIMIT;
    case COMPARE_ERROR;
    case INTERNAL_ERROR;
}

/**
 * Represents program execution metadata with validated fields.
 * @phpstan-type MetaData_Program array{
 *     exitcode: string, memory-bytes: string, time-used: string, time-result: string,
 *     stdin-bytes: string, stdout-bytes: string, stderr-bytes: string,
 *     cpu-time: string, sys-time: string, user-time: string, wall-time: string,
 *     entry_point?: string, output-truncated?: string, signal?: string
 * }
 */
readonly class ProgramMetadata
{
    public function __construct(
        public string $exitcode,
        public string $cpuTime,
        public string $wallTime,
        public string $memoryBytes,
        public string $timeResult,
        public string $stdoutBytes,
        public string $stderrBytes,
        public string $outputTruncated,
    ) {
    }

    /**
     * Create from raw metadata array with validation.
     * @param MetaData_Program $meta
     */
    public static function fromArray(array $meta): self
    {
        return new self(
            exitcode: $meta['exitcode'],
            cpuTime: $meta['cpu-time'],
            wallTime: $meta['wall-time'],
            memoryBytes: $meta['memory-bytes'],
            timeResult: $meta['time-result'],
            stdoutBytes: $meta['stdout-bytes'],
            stderrBytes: $meta['stderr-bytes'],
            outputTruncated: $meta['output-truncated'] ?? '',
        );
    }

    /**
     * Check if program exceeded time limit.
     */
    public function hasTimelimitExceeded(): bool
    {
        return str_contains($this->timeResult, 'timelimit');
    }

    /**
     * Check if program had a non-zero exit code.
     */
    public function hasRunError(): bool
    {
        return $this->exitcode !== '0';
    }

    /**
     * Check if stdout was truncated.
     */
    public function hasStdoutTruncated(): bool
    {
        return str_contains($this->outputTruncated, 'stdout');
    }
}

/**
 * Represents compare script execution metadata with validated fields.
 * @phpstan-type MetaData_Compare array{
 *     exitcode: string, memory-bytes: string, time-used: string, bytes-transferred: string,
 *     stdin-bytes: string, stdout-bytes: string, stderr-bytes: string, cpu-time: string,
 *     sys-time: string, user-time: string, wall-time: string, total-duration-use: string,
 *     output-truncated?: string, time-result?: string, validator-exited-first?: string
 * }
 */
readonly class CompareMetadata
{
    public function __construct(
        public string $exitcode,
        public bool   $validatorExitedFirst,
    ) {
    }

    /**
     * Create from raw metadata array with validation.
     * @param MetaData_Compare $meta
     */
    public static function fromArray(array $meta): self
    {
        return new self(
            exitcode: $meta['exitcode'],
            validatorExitedFirst: ($meta['validator-exited-first'] ?? '') === 'true',
        );
    }
}

/**
 * Input data for verdict determination, extracted from metadata files.
 * Uses proper value objects instead of raw arrays for type safety and validation.
 */
readonly class VerdictInput
{
    public function __construct(
        public ProgramMetadata $programMeta,
        public CompareMetadata $compareMeta,
        public int             $compareExitcode,
        public bool            $combinedRunCompare,
        public int             $programOutSize,
        public bool            $compareTimedOut = false,
    ) {
    }
}

/**
 * @phpstan-type JudgeTask array{submitid: ?string, contestid: ?string, judgetaskid: int, type: string, priority: int, jobid: ?string,
 *     uuid: ?string, compile_script_id: ?string, run_script_id: ?string, compare_script_id: ?string, testcase_id: ?string,
 *     testcase_hash: ?string, compile_config: ?string, run_config: ?string, compare_config: ?string, pass?: string
 * }
 * @phpstan-type JudgingRun array{runresult: string, start_time: string, end_time: string, runtime: string,
 *      output_run: string, output_error: string, output_system: string, metadata: string, output_diff: string,
 *      hostname: string, testcasedir: string, compare_metadata: string,
 *      team_message?: string, score?: string, pass?: string, passes?: string
 * }
 * @phpstan-type RunConfig array{time_limit: float, memory_limit: int, output_limit: int,
 *      process_limit: int, entry_point: ?string, pass_limit: int, hash: string, overshoot: int
 * }
 * @phpstan-type CompareConfig array{script_timelimit: int, script_memory_limit: int,
 *      script_filesize_limit: int, compare_args: string, combined_run_compare: bool,
 *      hash: string, is_scoring_problem: bool
 * }
 * @phpstan-import-type MetaData_Compare from CompareMetaData
 * @phpstan-import-type MetaData_Program from ProgramMetaData
 * This is called Generic, but is 1 on 1 connected with compile.meta
 * @phpstan-type MetaData_Generic array{
 *     exitcode: string, memory-bytes: string, time-used: string, time-result: string,
 *     output-truncated: string, stdin-bytes: string, stdout-bytes: string, stderr-bytes: string,
 *     cpu-time: string, sys-time: string, user-time: string, wall-time: string, entry_point?: string
 * }
 * The MetaData_Error is defined as having only 1 key so we make sure PHPStan triggers us to always handle that key first and
 * in case the key is not set, overwrite with a @var to the correct shape MetaData_{Generic,Compare,Program}
 * @phpstan-type MetaData_Error array{internal-error: string}
 * @phpstan-type MetaData MetaData_Compare|MetaData_Program|MetaData_Generic|MetaData_Error
 */
class JudgeDaemon
{
    private const FD_STDIN = 0;
    private const FD_STDOUT = 1;
    private const FD_STDERR = 2;

    // Exit codes from compare scripts
    private const COMPARE_EXITCODE_CORRECT = 42;
    private const COMPARE_EXITCODE_WRONG_ANSWER = 43;

    private const EXTERNAL_IDENTIFIER_REGEX = '/^[a-zA-Z0-9_.-]+$/';

    private static ?JudgeDaemon $instance = null;

    /**
     * @var array{id: string, user: string, pass: string, url: string,
     *        errorred: bool, waiting: bool, retrying: bool, last_attempt: int,
     *        ch?: CurlHandle|false
     *      }|null
     */
    private ?array $endpoint = null;
    /** @var array<string, mixed> */
    private array $domjudge_config = [];
    private string $myhost;
    private int $verbose = LOG_INFO;
    private ?string $daemonid = null;
    /** @var array<string, bool|string> */
    private array $options = [];

    private bool $exitsignalled = false;
    private bool $gracefulexitsignalled = false;

    private string $lastrequest = '';
    private float $waittime = self::INITIAL_WAITTIME_SEC;

    // Workdir with a currently set up chroot environment, if any.
    private ?string $lastWorkdir = null;

    /** @var array<string, true> Cached testcase input files already checked against their hash. */
    private array $verifiedTestcases = [];

    /** @var array<string, string[]> */
    private array $langexts = [];

    /** @var ?resource */
    private $lockfile;
    /** @var array<int, string> */
    private array $EXITCODES;
    private string $runuser;
    private string $rungroup;

    const INITIAL_WAITTIME_SEC = 0.1;
    const MAXIMAL_WAITTIME_SEC = 5.0;

    const SCRIPT_ID = 'judgedaemon';
    const CHROOT_SCRIPT = 'chroot-startstop.sh';

    public static function signalHandler(int $signal): void
    {
        self::$instance?->handleSignal($signal);
    }

    public function handleSignal(int $signal): void
    {
        logmsg(LOG_NOTICE, "Signal $signal received.");
        if ($signal === SIGHUP) {
            logmsg(LOG_NOTICE, "SIGHUP received, restarting.");
            $this->exitsignalled = true;
        } elseif ($signal === SIGUSR1) {
            $this->gracefulexitsignalled = true;
            logmsg(LOG_NOTICE, "SIGUSR1 received, finishing current judging and exiting.");
        } else {
            $this->exitsignalled = true;
            logmsg(LOG_NOTICE, "Received signal, exiting.");
        }
    }

    public function __construct()
    {
        self::$instance = $this;

        $readOptions = getopt("dv:n:hV", ["diskspace-error"]);
        if ($readOptions === false) {
            echo "Error: parsing options failed.\n";
            $this->usage();
        }
        $this->options = $readOptions;
        if (isset($this->options['v'])) {
            $this->options['verbose'] = $this->options['v'];
        }
        if (isset($this->options['n'])) {
            $this->options['daemonid'] = $this->options['n'];
        }

        if (isset($this->options['V'])) {
            $this->version();
        }
        if (isset($this->options['h'])) {
            $this->usage();
        }

        if (posix_getuid() == 0 || posix_geteuid() == 0) {
            echo "This program should not be run as root.\n";
            exit(1);
        }

        $hostname = gethostname();
        if ($hostname === false) {
            error("Could not determine hostname.");
        }
        $this->myhost = explode('.', $hostname)[0];
        if (isset($this->options['daemonid'])) {
            if (preg_match('/^\d+$/', $this->options['daemonid'])) {
                $this->myhost = $this->myhost . "-" . $this->options['daemonid'];
                $this->daemonid = $this->options['daemonid'];
            } else {
                echo "Invalid value for daemonid, must be positive integer.\n";
                exit(1);
            }
        }

        define('LOGFILE', LOGDIR . '/judge.' . $this->myhost . '.log');
        // We can only load this here after defining the LOGFILE.
        require(LIBDIR . '/lib.error.php');

        if (isset($this->options['verbose'])) {
            if (preg_match('/^\d+$/', $this->options['verbose'])) {
                $this->verbose = (int)$this->options['verbose'];
                if ($this->verbose >= LOG_DEBUG) {
                    // Also enable judging scripts debug output
                    putenv('DEBUG=1');
                }
            } else {
                error("Invalid value for verbose, must be positive integer.");
            }
        }

        global $verbose;
        $verbose = $this->verbose;

        $this->runuser = RUNUSER;
        if (isset($this->options['daemonid'])) {
            $this->runuser .= '-' . $this->options['daemonid'];
        }
        $this->rungroup = RUNGROUP;

        if ($this->runuser === posix_getpwuid(posix_geteuid())['name'] ||
            $this->rungroup === posix_getgrgid(posix_getegid())['name']
        ) {
            error("Do not run the judgedaemon as the runuser or rungroup.");
        }

        // Set static environment variables for passing path configuration
        // to called programs:
        putenv('DJ_BINDIR=' . BINDIR);
        putenv('DJ_ETCDIR=' . ETCDIR);
        putenv('DJ_JUDGEDIR=' . JUDGEDIR);
        putenv('DJ_LIBDIR=' . LIBDIR);
        putenv('DJ_LIBJUDGEDIR=' . LIBJUDGEDIR);
        putenv('DJ_LOGDIR=' . LOGDIR);
        putenv('RUNUSER=' . $this->runuser);
        putenv('RUNGROUP=' . $this->rungroup);

        global $EXITCODES;
        $this->EXITCODES = $EXITCODES;
        foreach ($this->EXITCODES as $code => $name) {
            $var = 'E_' . strtoupper(str_replace('-', '_', $name));
            putenv($var . '=' . $code);
        }

        // Pass SYSLOG variable via environment for compare program
        // In the default config this is always defined in etc/judgehost-config.php but people can disable it.
        if (defined('SYSLOG') && SYSLOG) {
            putenv('DJ_SYSLOG=' . SYSLOG);
        }

        // The judgedaemon calls itself to send judging results back to the API
        // asynchronously. See the handling of the 'e' option below. The code here
        // should only be run during a normal judgedaemon start.
        if (empty($this->options['e'])) {
            if (!posix_getpwnam($this->runuser)) {
                error("runuser $this->runuser does not exist.");
            }

            define('LOCKFILE', RUNDIR . '/judge.' . $this->myhost . '.lock');
            if (($this->lockfile = fopen(LOCKFILE, 'c')) === false) {
                error("cannot open lockfile '" . LOCKFILE . "' for writing");
            }
            if (!flock($this->lockfile, LOCK_EX | LOCK_NB)) {
                error("cannot lock '" . LOCKFILE . "', is another judgedaemon already running?");
            }
            if (!ftruncate($this->lockfile, 0) || fwrite($this->lockfile, (string)getmypid()) === false) {
                error("cannot write PID to '" . LOCKFILE . "'");
            }

            $output = [];
            exec("ps -u '$this->runuser' -o pid= -o comm=", $output, $retval);
            if (count($output) !== 0) {
                error("found processes still running as '$this->runuser', check manually:\n" .
                    implode("\n", $output));
            }

            logmsg(LOG_NOTICE, "Judge started on $this->myhost [DOMjudge/" . DOMJUDGE_VERSION . "]");
        }

        $this->initsignals();

        $this->readCredentials();
    }

    public function run(): never
    {
        $this->initialize();

        // Constantly check API for outstanding judgetasks, cycling through all
        // configured endpoints.
        $this->loop();
    }

    /**
     * @param MetaData_Error $metadata
     */
    private function handleMetaInternalError(?int $judgetaskid, array $metadata): void
    {
        // Unexpected situation during setup of the submission, so disable the judgehost itself as no
        // submission should be able to break runguard
        // TODO: Add suggestion for what to do in case this submission breaks for all judgehosts, violating above statement
        // would we advise ignoring the submission or changing the database etc.
        $this->disable('judgehost', 'hostname', $this->myhost, "Running submission caused a crash/error in runguard: " . $metadata['internal-error'], $judgetaskid);
    }

    private function initialize(): void
    {
        // Set umask to allow group and other access, as this is needed for the
        // unprivileged user.
        umask(0022);

        // Check basic prerequisites for chroot at judgehost startup
        logmsg(LOG_INFO, "🔏 Executing chroot script: '" . self::CHROOT_SCRIPT . " check'");
        if (!$this->runCommandSafe([LIBJUDGEDIR . '/' . self::CHROOT_SCRIPT, 'check'])) {
            error("chroot validation check failed");
        }

        $this->registerJudgehost();

        // Populate the DOMjudge configuration initially
        $this->djconfigRefresh();

        // Prepopulate default language extensions, afterwards update based on
        // domserver config.
        $this->langexts = [
            'c' => ['c'],
            'cpp' => ['cpp', 'C', 'cc'],
            'java' => ['java'],
            'py' => ['py'],
        ];
        $domserver_languages = dj_json_decode($this->request('languages', 'GET'));
        foreach ($domserver_languages as $language) {
            $id = $language['id'];
            if (key_exists($id, $this->langexts)) {
                $this->langexts[$id] = $language['extensions'];
            }
        }
    }

    private function loop(): never
    {
        $workdirpath = JUDGEDIR . "/$this->myhost/endpoint-" . $this->endpoint['id'];

        while (true) {
            if ($this->endpoint['errorred']) {
                $this->registerJudgehost();
            }

            if ($this->endpoint['waiting']) {
                dj_sleep($this->waittime);
                $this->waittime = min($this->waittime * 2, self::MAXIMAL_WAITTIME_SEC);
            } else {
                $this->waittime = self::INITIAL_WAITTIME_SEC;
            }

            // Check whether we have received an exit signal
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
            if (function_exists('pcntl_waitpid')) {
                // Reap any finished child processes.
                while (true) {
                    $ret = pcntl_waitpid(-1, $status, WNOHANG);
                    if ($ret <= 0) {
                        if ($ret < 0) {
                            $errno = pcntl_get_last_error();
                            // 10 is ECHLD (not defined in PHP unfortunately),
                            // indicating that we didn't find any child to be
                            // reaped
                            if ($errno != 10) {
                                logmsg(
                                    LOG_WARNING,
                                    "pcntl_waitpid returned $ret when trying to reap child processes: "
                                    . pcntl_strerror($errno)
                                );
                            }
                        }

                        break;
                    }
                }
            }
            if ($this->exitsignalled) {
                logmsg(LOG_NOTICE, "Received signal, exiting.");
                $this->closeCurlHandles();
                fclose($this->lockfile);
                exit;
            }

            if ($this->endpoint['errorred']) {
                continue;
            }


            if ($this->endpoint['waiting'] === false) {
                $this->checkDiskSpace($workdirpath);
            }

            // Request open judge tasks to be executed.
            // Any errors will be treated as non-fatal: we will just keep on retrying in this loop.
            $row = $this->fetchWork();

            // If $row is null, an error occurred; we marked the endpoint already as errorred above.
            if (is_null($row)) {
                // If fetching work failed, it might still have been assigned to us.
                // To be sure, we give it back.
                logmsg(LOG_WARNING, "Fetching work failed, giving back any potentially assigned work.");
                // As a side-effect, registerJudgehost will
                // - give back any work that has been assigned to us,
                // - and set up a new curl handle (which is what we want in these situations anyway).
                $this->registerJudgehost();
                continue;
            } else {
                $row = dj_json_decode($row);
            }

            // Nothing returned -> no open work for us.
            if (empty($row)) {
                if (!$this->endpoint["waiting"]) {
                    $this->endpoint["waiting"] = true;
                    $this->maybeCleanupJudging();
                    logmsg(LOG_INFO, "No submissions in queue (for endpoint " . $this->endpoint['id'] . "), waiting...");
                    $judgehosts = $this->request('judgehosts', 'GET');
                    if ($judgehosts !== null) {
                        $judgehosts = dj_json_decode($judgehosts);
                        $judgehost = array_values(array_filter($judgehosts, fn ($j) => $j['hostname'] === $this->myhost))[0];
                        if (!isset($judgehost['enabled']) || !$judgehost['enabled']) {
                            logmsg(LOG_WARNING, "Judgehost needs to be enabled in web interface.");
                        }
                    }
                }
                continue;
            }

            // We have gotten a work packet.
            $this->endpoint["waiting"] = false;

            // All tasks are guaranteed to be of the same type.
            // If $row is empty, we already continued.
            // If $row[0] is not set, or $row[0]['type'] is not set, something is wrong.
            if (!isset($row[0]['type'])) {
                logmsg(LOG_ERR, "Received work packet with invalid format: 'type' not found in first element.");
                continue;
            }
            $type = $row[0]['type'];

            $this->handleTask($type, $row, $workdirpath);
        }
    }

    /**
     * @param JudgeTask[] $row
     */
    private function handleJudgingTask(array $row, string $workdirpath, string $workdir): void
    {
        $success_file = "$workdir/.uuid_pid";
        $expected_uuid_pid = $row[0]['uuid'] . '_' . (string)getmypid();

        $needs_cleanup = false;
        if ($this->lastWorkdir !== $workdir) {
            // Switching between workdirs requires cleanup.
            $needs_cleanup = true;
        }
        if (file_exists($workdir)) {
            // If the workdir still exists we need to check whether it may be a left-over from a previous database.
            // If that is the case, we need to rename it and potentially clean up.
            if (file_exists($success_file)) {
                $old_uuid_pid = file_get_contents($success_file);
                if ($old_uuid_pid !== $expected_uuid_pid) {
                    $needs_cleanup = true;
                    unlink($success_file);
                }
            } else {
                $old_uuid_pid = 'n/a';
                $needs_cleanup = true;
            }

            // Either the file didn't exist or we deleted it above.
            if (!file_exists($success_file)) {
                $oldworkdir = $workdir . '-old-' . getmypid() . '-' . date('Y-m-d_H:i');
                if (!rename($workdir, $oldworkdir)) {
                    error("Could not rename stale working directory to '$oldworkdir'.");
                }
                @chmod($oldworkdir, 0700);
                warning("Found stale working directory; renamed to '$oldworkdir'.");
            }
        }

        if ($needs_cleanup) {
            $this->maybeCleanupJudging();
        }


        if (!$this->runCommandSafe(['mkdir', '-p', "$workdir/compile"])) {
            error("Could not create '$workdir/compile'");
        }

        chmod($workdir, 0755);

        if (!chdir($workdir)) {
            error("Could not chdir to '$workdir'");
        }

        if ($this->lastWorkdir !== $workdir) {
            // create chroot environment
            logmsg(LOG_INFO, "  🔒 Executing chroot script: '" . self::CHROOT_SCRIPT . " start'");
            if (!$this->runCommandSafe([LIBJUDGEDIR . '/' . self::CHROOT_SCRIPT, 'start'], $retval, cwd: $workdir)) {
                logmsg(LOG_ERR, "chroot script exited with exitcode $retval");
                $this->disable('judgehost', 'hostname', $this->myhost, "chroot script exited with exitcode $retval on $this->myhost");
                return;
            }

            // Refresh config at start of each batch.
            $this->djconfigRefresh();

            $this->lastWorkdir = $workdir;
        }

        // Make sure the workdir is accessible for the domjudge-run user.
        // Will be revoked again after this run finished.
        foreach ($row as $judgetask) {
            if (!$this->compileAndRunSubmission($judgetask, $workdirpath)) {
                // Potentially return remaining outstanding judgetasks here.
                $returnedJudgings = $this->request('judgehosts', 'POST', ['hostname' => urlencode($this->myhost)], false);
                if ($returnedJudgings !== null) {
                    $returnedJudgings = dj_json_decode($returnedJudgings);
                    foreach ($returnedJudgings as $jud) {
                        $workdir = $this->judgingDirectory($workdirpath, $jud);
                        @chmod($workdir, 0700);
                        logmsg(LOG_WARNING, "  🔙 Returned unfinished judging with jobid " . $jud['jobid'] .
                            " in my name; given back unfinished runs from me.");
                    }
                }
                break;
            }
        }

        file_put_contents($success_file, $expected_uuid_pid);

        // Check if we were interrupted while judging, if so, exit (to avoid sleeping)
        if ($this->exitsignalled) {
            logmsg(LOG_NOTICE, "Received signal, exiting.");
            $this->closeCurlHandles();
            fclose($this->lockfile);
            exit;
        }
    }

    /**
     * @param JudgeTask[] $row
     */
    private function handleDebugInfoTask(array $row, string $workdirpath, string $workdir): void
    {
        $this->maybeCleanupJudging();
        foreach ($row as $judgeTask) {
            if (isset($judgeTask['run_script_id'])) {
                // Full debug package requested.
                $run_config = dj_json_decode($judgeTask['run_config']);
                $tmpfile = tempnam(TMPDIR, 'full_debug_package_');
                [$runpath, $error] = $this->fetchExecutable(
                    $workdirpath,
                    'debug',
                    $judgeTask['run_script_id'],
                    $run_config['hash'],
                    $judgeTask['judgetaskid']
                );

                if (!$this->runCommandSafe([$runpath, $workdir, $tmpfile])) {
                    $this->disable('run_script', 'run_script_id', $judgeTask['run_script_id'], "Running '$runpath' failed.");
                }

                $this->request(
                    sprintf(
                        'judgehosts/add-debug-info/%s/%s',
                        urlencode($this->myhost),
                        urlencode((string)$judgeTask['judgetaskid'])
                    ),
                    'POST',
                    ['full_debug' => $this->restEncodeFile($tmpfile, false)],
                    false
                );
                unlink($tmpfile);

                logmsg(LOG_INFO, "  ⇡ Uploading debug package of workdir $workdir.");
            } else {
                // Retrieving full team output for a particular testcase.
                $testcasedir = $workdir . "/testcase" . sprintf('%05d', $judgeTask['testcase_id']);
                $this->request(
                    sprintf(
                        'judgehosts/add-debug-info/%s/%s',
                        urlencode($this->myhost),
                        urlencode((string)$judgeTask['judgetaskid'])
                    ),
                    'POST',
                    ['output_run' => $this->restEncodeFile($testcasedir . '/' . $judgeTask['pass'] . '/program.out', false)],
                    false
                );
                logmsg(LOG_INFO, "  ⇡ Uploading full output of testcase $judgeTask[testcase_id].");
            }
        }
    }

    /**
     * @param JudgeTask[] $row
     */
    private function handlePrefetchTask(array $row, string $workdirpath): void
    {
        $this->maybeCleanupJudging();
        foreach ($row as $judgeTask) {
            foreach (['compile', 'run', 'compare'] as $script_type) {
                if (!empty($judgeTask[$script_type . '_script_id']) && !empty($judgeTask[$script_type . '_config'])) {
                    $config = dj_json_decode($judgeTask[$script_type . '_config']);
                    $combined_run_compare = $script_type == 'run' && ($config['combined_run_compare'] ?? false);
                    if (!empty($config['hash'])) {
                        [$execrunpath, $error] = $this->fetchExecutable(
                            $workdirpath,
                            $script_type,
                            $judgeTask[$script_type . '_script_id'],
                            $config['hash'],
                            $judgeTask['judgetaskid'],
                            $combined_run_compare
                        );
                    }
                }
            }
            if (!empty($judgeTask['testcase_id'])) {
                $this->fetchTestcase($workdirpath, $judgeTask['testcase_id'], $judgeTask['judgetaskid'], $judgeTask['testcase_hash']);
            }
        }
        logmsg(LOG_INFO, "  🔥 Pre-heating judgehost completed.");
    }

    /**
     * @param JudgeTask[] $row
     */
    private function handleTask(string $type, array $row, string $workdirpath): void
    {
        if ($type == 'try_again') {
            if (!$this->endpoint['retrying']) {
                logmsg(LOG_INFO, "API indicated to retry fetching work (this might take a while to clean up).");
            }
            $this->endpoint['retrying'] = true;
            return;
        }
        $this->endpoint['retrying'] = false;

        logmsg(
            LOG_INFO,
            "⇝ Received " . sizeof($row) . " '" . $type . "' judge tasks (endpoint " . $this->endpoint['id'] . ")"
        );

        if ($type == 'prefetch') {
            $this->handlePrefetchTask($row, $workdirpath);
            return;
        }

        if ($type == 'debug_info') {
            // Create workdir for debugging only if needed.
            $workdir = $this->judgingDirectory($workdirpath, $row[0]);
            logmsg(LOG_INFO, "  Working directory: $workdir");

            $this->handleDebugInfoTask($row, $workdirpath, $workdir);
            return;
        }

        // Create workdir for judging.
        $workdir = $this->judgingDirectory($workdirpath, $row[0]);
        logmsg(LOG_INFO, "  Working directory: $workdir");
        $this->handleJudgingTask($row, $workdirpath, $workdir);
    }

    private function fetchWork(): string|bool|null
    {
        return $this->request('judgehosts/fetch-work', 'POST', ['hostname' => $this->myhost], false);
    }

    private function checkDiskSpace(string $workdirpath): void
    {
        // Check for available disk space
        $free_space = disk_free_space(JUDGEDIR);
        $allowed_free_space = $this->djconfigGetValue('diskspace_error'); // in kB
        if ($free_space < 1024 * $allowed_free_space) {
            $after = disk_free_space(JUDGEDIR);
            if (!isset($this->options['diskspace-error'])) {
                $candidateDirs = [];
                foreach (scandir($workdirpath) as $subdir) {
                    if (is_numeric($subdir) && is_dir(($workdirpath . "/" . $subdir))) {
                        $candidateDirs[] = $workdirpath . "/" . $subdir;
                    }
                }
                uasort($candidateDirs, fn ($a, $b) => filemtime($a) <=> filemtime($b));
                $after = $before = disk_free_space(JUDGEDIR);
                logmsg(
                    LOG_INFO,
                    "🗑 Low on diskspace, cleaning up (" . count($candidateDirs) . " potential candidates)."
                );
                $cnt = 0;
                foreach ($candidateDirs as $d) {
                    $cnt++;
                    logmsg(LOG_INFO, "  - deleting $d");
                    if (!$this->runCommandSafe(['rm', '-rf', $d])) {
                        logmsg(LOG_WARNING, "Deleting '$d' was unsuccessful.");
                    }
                    $after = disk_free_space(JUDGEDIR);
                    if ($after >= 1024 * $allowed_free_space) {
                        break;
                    }
                }
                logmsg(
                    LOG_INFO,
                    "🗑 Cleaned up $cnt old judging directories; increased free space by " .
                    sprintf("%01.2fMB.", ($after - $before) / (1024 * 1024))
                );
                $cachePath = $workdirpath . '/testcase';
                if ($after < 1024 * $allowed_free_space &&
                    (file_exists($cachePath) || is_link($cachePath))) {
                    $cacheBefore = $after;
                    logmsg(LOG_INFO, "  - deleting testcase cache '$cachePath'");
                    $cleared = $this->clearTestcaseCache($workdirpath);
                    $after = disk_free_space(JUDGEDIR);
                    if (!$cleared) {
                        logmsg(LOG_WARNING, "Deleting testcase cache '$cachePath' was unsuccessful.");
                    } else {
                        logmsg(
                            LOG_INFO,
                            "🗑 Cleared testcase cache; increased free space by " .
                            sprintf("%01.2fMB.", ($after - $cacheBefore) / (1024 * 1024))
                        );
                    }
                }
            }
            if ($after < 1024 * $allowed_free_space) {
                $free_abs = sprintf("%01.2fGB", $after / (1024 * 1024 * 1024));
                logmsg(LOG_ERR, "Low on disk space: $free_abs free, clean up or " .
                    "change 'diskspace error' value in config before resolving this error.");

                $this->disable('judgehost', 'hostname', $this->myhost, "low on disk space on $this->myhost");
            }
        }
    }

    private function clearTestcaseCache(string $workdirpath): bool
    {
        $this->verifiedTestcases = [];
        $cachePath = $workdirpath . '/testcase';
        if ((file_exists($cachePath) || is_link($cachePath)) &&
            !$this->runCommandSafe(['rm', '-rf', '--', $cachePath])) {
            return false;
        }

        if (!mkdir($cachePath, 0700, true)) {
            return false;
        }

        return chmod($cachePath, 0700);
    }

    /**
     * @param JudgeTask $judgeTask
     */
    private function judgingDirectory(string $workdirpath, array $judgeTask): string
    {
        if (filter_var($judgeTask['submitid'], FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => self::EXTERNAL_IDENTIFIER_REGEX]]) === false ||
            filter_var($judgeTask['jobid'], FILTER_VALIDATE_INT) === false) {
            error("Malformed data returned in judgeTask IDs: " . var_export($judgeTask, true));
        }

        return $workdirpath . '/'
            . $judgeTask['submitid'] . '/'
            . $judgeTask['jobid'];
    }

    private function readCredentials(): void
    {
        $credfile = ETCDIR . '/restapi.secret';
        if (!is_readable($credfile)) {
            error("REST API credentials file " . $credfile . " is not readable or does not exist.");
        }
        $credentials = file($credfile);
        if ($credentials === false) {
            error("Error reading REST API credentials file " . $credfile);
        }
        $lineno = 0;
        foreach ($credentials as $credential) {
            ++$lineno;
            $credential = trim($credential);
            if ($credential === '' || $credential[0] === '#') {
                continue;
            }
            $items = preg_split("/\s+/", $credential);
            if ($items === false) {
                error("Failed parsing in line $lineno.");
            }
            if (count($items) !== 4) {
                error("Error parsing REST API credentials. Invalid format in line $lineno.");
            }
            [$endpointID, $resturl, $restuser, $restpass] = $items;

            if ($this->endpoint !== null) {
                error("Error parsing REST API credentials. Multiple endpoints are not supported.");
            }
            $this->endpoint = [
                "id" => $endpointID,
                "url" => $resturl,
                "user" => $restuser,
                "pass" => $restpass,
                "waiting" => false,
                "errorred" => false,
                "last_attempt" => -1,
                "retrying" => false,
            ];
        }
        if ($this->endpoint === null) {
            error("Error parsing REST API credentials: no endpoints found.");
        }
    }

    private function setupCurlHandle(string $restuser, string $restpass): CurlHandle|false
    {
        $curl_handle = curl_init();
        curl_setopt($curl_handle, CURLOPT_USERAGENT, "DOMjudge/" . DOMJUDGE_VERSION);
        curl_setopt($curl_handle, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($curl_handle, CURLOPT_USERPWD, $restuser . ":" . $restpass);
        curl_setopt($curl_handle, CURLOPT_RETURNTRANSFER, true);

        // Forked processes inherit their parents socket state. HTTP2, uses a *single* TCP connection and multiplexes
        // different 'connections' (streams) over this single connection. A closed stream can cause the entire connection
        // to close even when it is still used. This causes a 499 error on the DOMserver. 499 is a nginx specific status
        // code signaling the client disconnected before data could be sent back. This can result in (for instance) work
        // being handed out to a judgehost, but because the connection closes the work is 'lost' causing a submission to
        // be stuck in judging. Setting this option ensures the next request establishes a fresh TCP connection.
        curl_setopt($curl_handle, CURLOPT_FRESH_CONNECT, true);
        return $curl_handle;
    }

    private function closeCurlHandles(): void
    {
        if (!empty($this->endpoint['ch'])) {
            unset($this->endpoint['ch']);
        }
    }

    /**
     * @param array<string, string>|string $data
     */
    private function request(string $url, string $verb = 'GET', string|array $data = '', bool $failonerror = true): string|bool|null
    {
        // Don't flood the log with requests for new judgings every few seconds.
        if (str_starts_with($url, 'judgehosts/fetch-work') && $verb === 'POST') {
            if ($this->lastrequest !== $url) {
                logmsg(LOG_DEBUG, "API request $verb $url");
                $this->lastrequest = $url;
            }
        } else {
            logmsg(LOG_DEBUG, "API request $verb $url");
            $this->lastrequest = $url;
        }

        $requestUrl = $this->endpoint['url'] . "/" . $url;
        $curl_handle = $this->endpoint['ch'];
        if ($verb == 'GET') {
            $requestUrl .= '?' . $data;
        }

        curl_setopt($curl_handle, CURLOPT_URL, $requestUrl);

        curl_setopt($curl_handle, CURLOPT_CUSTOMREQUEST, $verb);
        curl_setopt($curl_handle, CURLOPT_HTTPHEADER, []);
        if ($verb == 'POST') {
            curl_setopt($curl_handle, CURLOPT_POST, true);
            if (is_array($data)) {
                curl_setopt($curl_handle, CURLOPT_HTTPHEADER, ['Content-Type: multipart/form-data']);
            }
        }
        if ($verb == 'POST' || $verb == 'PUT') {
            curl_setopt($curl_handle, CURLOPT_POSTFIELDS, $data);
        } else {
            curl_setopt($curl_handle, CURLOPT_POST, false);
            curl_setopt($curl_handle, CURLOPT_HTTPGET, true);
        }

        $delay_in_sec = BACKOFF_INITIAL_DELAY_SEC;
        $succeeded = false;
        $response = null;
        $errstr = null;
        $noRetry = false;

        for ($trial = 1; $trial <= BACKOFF_STEPS; $trial++) {
            $response = curl_exec($curl_handle);
            if ($response === false) {
                $errstr = "Error while executing curl $verb to url " . $requestUrl . ": " . curl_error($curl_handle);
            } else {
                $status = curl_getinfo($curl_handle, CURLINFO_HTTP_CODE);
                if ($status == 401) {
                    $errstr = "Authentication failed (error $status) while contacting $requestUrl. " .
                        "Check credentials in restapi.secret.";
                    // Do not retry on authentication failures.
                    break;
                } elseif ($status < 200 || $status >= 300) {
                    $json = dj_json_try_decode($response);
                    if ($json !== null) {
                        if (isset($json['retry']) && $json['retry'] === false) {
                            $noRetry = true;
                        }
                        $response = $json['message'] ?? $response;
                        if (isset($json['trace'][0]['file'])) {
                            $response .= ' at ' . $json['trace'][0]['file'] . ':' . ($json['trace'][0]['line'] ?? '?');
                        }
                    }
                    $errstr = "Error while executing curl $verb to url " . $requestUrl .
                        ": http status code: " . $status .
                        ", request size = " . strlen(print_r($data, true)) .
                        ", response: " . $response;
                    if ($noRetry) {
                        // Server indicated not to retry this request.
                        break;
                    }
                } else {
                    $succeeded = true;
                    break;
                }
            }
            if ($trial == BACKOFF_STEPS) {
                $errstr .= ", Retry limit reached.";
            } else {
                $retry_in_sec = $delay_in_sec + BACKOFF_JITTER_SEC * random_int(0, mt_getrandmax()) / mt_getrandmax();
                $warnstr = $errstr . ", Retrying after " .
                    round($retry_in_sec, 2) . "sec... (" . $trial . "/" . BACKOFF_STEPS . ")";
                warning($warnstr);
                dj_sleep($retry_in_sec);
                $delay_in_sec *= BACKOFF_FACTOR;
            }
        }
        if (!$succeeded) {
            if ($noRetry) {
                // Server indicated not to retry; treat as non-fatal.
                warning($errstr);
                return null;
            } elseif ($failonerror) {
                error($errstr);
            } else {
                warning($errstr);
                $this->endpoint['errorred'] = true;
                return null;
            }
        }

        if ($this->endpoint['errorred']) {
            $this->endpoint['errorred'] = false;
            $this->endpoint['waiting'] = false;
            logmsg(LOG_NOTICE, "Reconnected to endpoint " . $this->endpoint['id'] . ".");
        }

        return $response;
    }

    private function djconfigRefresh(): void
    {
        $res = $this->request('config', 'GET');
        $res = dj_json_decode($res);
        $this->domjudge_config = $res;
    }

    private function djconfigGetValue(string $name): mixed
    {
        if (empty($this->domjudge_config)) {
            $this->djconfigRefresh();
        }

        if (!array_key_exists($name, $this->domjudge_config)) {
            error("Configuration value '$name' not found in config.");
        }
        return $this->domjudge_config[$name];
    }

    private function restEncodeFile(string $file, bool|int $sizelimit = true): string
    {
        $maxsize = null;
        if ($sizelimit === true) {
            $maxsize = (int)$this->djconfigGetValue('output_storage_limit');
        } elseif ($sizelimit === false || $sizelimit == -1) {
            $maxsize = -1;
        } elseif ($sizelimit > 0) {
            $maxsize = $sizelimit;
        } else {
            error("Invalid argument sizelimit = '$sizelimit' specified.");
        }
        return base64_encode(dj_file_get_contents($file, $maxsize));
    }

    private function usage(): never
    {
        echo "Usage: " . self::SCRIPT_ID . " [OPTION]...\n" .
            "Start the judgedaemon.\n\n" .
            "  -n <id>           bind to CPU <id> and user " . RUNUSER . "-<id>\n" .
            "  --diskspace-error send internal error on low diskspace; if not set,\n" .
            "                      the judgedaemon will try to clean up and continue\n" .
            "  -v <level>        set verbosity to <level>; these are syslog levels:\n" .
            "                      default is LOG_INFO = 6, max is LOG_DEBUG = 7\n" .
            "  -h                display this help and exit\n" .
            "  -V                output version information and exit\n\n";
        exit;
    }

    private function version(): never
    {
        echo self::SCRIPT_ID . " for DOMjudge version " . DOMJUDGE_VERSION . "\n";
        echo "Written by the DOMjudge developers\n\n";
        echo "DOMjudge comes with ABSOLUTELY NO WARRANTY.  This is free software, and you\n";
        echo "are welcome to redistribute it under certain conditions.  See the GNU\n";
        echo "General Public Licence for details.\n";
        exit;
    }

    private function readJudgehostLog(int $numLines = 20): string
    {
        ob_start();
        passthru("tail -n $numLines " . dj_escapeshellarg(LOGFILE));
        return trim(ob_get_clean());
    }

    /**
     * Recursively hardlink all entries from $src directory into $dst directory.
     * Preserves symlinks (no dereference) and recreates subdirectories.
     */
    private function hardlinkRecursive(string $src, string $dst): void
    {
        foreach (scandir($src) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $srcPath = "$src/$entry";
            $dstPath = "$dst/$entry";
            if (is_link($srcPath)) {
                $target = readlink($srcPath);
                if (!symlink($target, $dstPath)) {
                    error("Could not symlink '$srcPath' to '$dstPath'");
                }
            } elseif (is_dir($srcPath)) {
                if (!mkdir($dstPath, 0755, true)) {
                    error("Could not create directory '$dstPath'");
                }
                $this->hardlinkRecursive($srcPath, $dstPath);
            } else {
                if (!link($srcPath, $dstPath)) {
                    error("Could not hardlink '$srcPath' to '$dstPath'");
                }
            }
        }
    }

    /**
     * Recreate the result directory for a testcase attempt.
     *
     * A task can be returned and fetched again by the same judgedaemon. Never
     * reuse output, feedback, or hardlinks from an earlier attempt.
     */
    private function resetTestcaseDirectory(string $testcasedir): bool
    {
        if ((file_exists($testcasedir) || is_link($testcasedir)) &&
            !$this->runCommandSafe(['rm', '-rf', '--', $testcasedir])) {
            return false;
        }

        return mkdir($testcasedir, 0755, true);
    }

    /**
     * Recursively adjust permission bits of $path and everything below it,
     * like `chmod -R`: the bits in $add are turned on, the bits in $remove are
     * turned off, all other bits (including setuid/setgid/sticky) are left
     * untouched. Symbolic links are not followed, matching `chmod -R` and
     * avoiding chmod'ing files outside the tree via a planted symlink.
     * Returns false on the first failure.
     */
    private function chmodRecursive(string $path, int $add, int $remove): bool
    {
        if (is_link($path)) {
            return true;
        }
        $perms = fileperms($path);
        if ($perms === false) {
            return false;
        }
        $newPerms = (($perms & 07777) | $add) & ~$remove;

        // We can only recurse into a directory while we (its owner) may read and
        // enter it (owner r+x, 0500). If it is already enterable, recurse first
        // and chmod afterwards (post-order), so a change that revokes access
        // still reaches the children first. Otherwise chmod first (pre-order),
        // so a directory we are opening up becomes enterable before we descend.
        // This keeps the walk correct for adding and removing any bits.
        $isDir = is_dir($path);
        $recurseFirst = $isDir && ($perms & 0500) === 0500;

        if (!$recurseFirst && !chmod($path, $newPerms)) {
            return false;
        }
        if ($isDir) {
            $entries = scandir($path);
            if ($entries === false) {
                // Could not read the directory (e.g. a subdirectory the compare
                // script left unreadable); report failure like `chmod -R` does.
                return false;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (!$this->chmodRecursive("$path/$entry", $add, $remove)) {
                    return false;
                }
            }
        }
        if ($recurseFirst && !chmod($path, $newPerms)) {
            return false;
        }
        return true;
    }

    /**
     * @param string[] $command_parts
     * @param int|DONT_CARE $retval
     * @param ?string $cwd Working directory for the command; defaults to that of the daemon.
     */
    private function runCommandSafe(
        array $command_parts, &$retval = DONT_CARE, bool $log_nonzero_exitcode = true,
        ?string $stdin_source = null, ?string $stdout_target = null, ?string $stderr_target = null,
        ?string $cwd = null
    ): bool {
        if (empty($command_parts)) {
            logmsg(LOG_WARNING, "Need at least the command that should be called.");
            $retval = -1;
            return false;
        }

        $stderr_temp = null;
        if ($stderr_target === null && $log_nonzero_exitcode) {
            $stderr_temp = tempnam(TMPDIR, 'runCommandSafe_stderr_');
            $stderr_target = $stderr_temp;
        }

        // Use proc_open for secure process execution with proper I/O redirection.
        // We use file redirection instead of pipes to avoid deadlocks when the
        // pipe buffer fills up and we are not reading from it.
        $descriptorspec = [
            self::FD_STDIN  => ['file', $stdin_source  ?: '/dev/null', 'r'],
            self::FD_STDOUT => ['file', $stdout_target ?: '/dev/null', 'w'],
            self::FD_STDERR => ['file', $stderr_target ?: '/dev/null', 'w'],
        ];

        $command_string = implode(' ', array_map(dj_escapeshellarg(...), $command_parts));
        logmsg(LOG_DEBUG, "Executing command: $command_string" . ($cwd !== null ? " (in '$cwd')" : ''));

        // Pass the command as an array so proc_open() execvp()'s it directly
        // instead of running it through `/bin/sh -c`. This avoids one shell
        // process per call and is safer, as no shell command line (that would
        // need escaping) is ever constructed.
        $process = proc_open($command_parts, $descriptorspec, $pipes, $cwd);
        if (!is_resource($process)) {
            logmsg(LOG_ERR, "Failed to start process: $command_string");
            if ($stderr_temp !== null) {
                unlink($stderr_temp);
            }
            $retval = -1;
            return false;
        }

        $retval_local = proc_close($process);
        if ($retval !== DONT_CARE) {
            $retval = $retval_local;
        } // phpcs:ignore Generic.ControlStructures.InlineControlStructure.NotAllowed

        if ($retval_local !== 0) {
            if ($log_nonzero_exitcode) {
                $stderr_output = '';
                if ($stderr_temp !== null && file_exists($stderr_temp)) {
                    $stderr_output = trim(dj_file_get_contents($stderr_temp, 4096));
                }
                $error_msg = "Command failed with exit code $retval_local: $command_string";
                if ($stderr_output !== '') {
                    $error_msg .= "\nStderr output:\n" . $stderr_output;
                }
                logmsg(LOG_WARNING, $error_msg);
            }
        }

        if ($stderr_temp !== null && file_exists($stderr_temp)) {
            unlink($stderr_temp);
        }

        return $retval_local === 0;
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function fetchExecutable(
        string $workdirpath,
        string $type,
        string $execid,
        string $hash,
        int    $judgeTaskId,
        bool   $combined_run_compare = false
    ): array {
        [$execrunpath, $error, $buildlogpath] = $this->fetchExecutableInternal($workdirpath, $type, $execid, $hash, $combined_run_compare);
        if (isset($error)) {
            $extra_log = null;
            if ($buildlogpath !== null) {
                $extra_log = dj_file_get_contents($buildlogpath, 4096);
            }
            logmsg(
                LOG_ERR,
                "Fetching executable failed for $type script '$execid': " . $error
            );
            $description = "$execid: fetch, compile, or deploy of $type script failed.";
            $this->disable(
                $type . '_script',
                $type . '_script_id',
                $execid,
                $description,
                $judgeTaskId,
                $extra_log
            );
        }
        return [$execrunpath, $error];
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private function fetchExecutableInternal(
        string $workdirpath,
        string $type,
        string $execid,
        string $hash,
        bool   $combined_run_compare = false
    ): array {
        $execdir = join('/', [
            $workdirpath,
            'executable',
            $type,
            $execid,
            $hash
        ]);
        $execdeploypath = $execdir . '/.deployed';
        $execbuilddir = $execdir . '/build';
        $execbuildpath = $execbuilddir . '/build';
        $execrunpath = $execbuilddir . '/run';
        $execrunjurypath = $execbuilddir . '/runjury';
        if (!is_dir($execdir) || !file_exists($execdeploypath) ||
            ($combined_run_compare && file_get_contents(LIBJUDGEDIR . '/run-interactive.sh') !== file_get_contents($execrunpath))) {
            if (!$this->runCommandSafe(['rm', '-rf', $execdir, $execbuilddir])) {
                $this->disable('judgehost', 'hostname', $this->myhost, "Deleting '$execdir' or '$execbuilddir' was unsuccessful.");
            }
            if (!$this->runCommandSafe(['mkdir', '-p', $execbuilddir])) {
                $this->disable('judgehost', 'hostname', $this->myhost, "Could not create directory '$execbuilddir'");
            }

            logmsg(LOG_INFO, "  💾 Fetching new executable '$type/$execid' with hash '$hash'.");
            $content = $this->request(sprintf('judgehosts/get_files/%s/%s', $type, $execid), 'GET');
            $files = dj_json_decode($content);
            unset($content);
            $filesArray = [];
            foreach ($files as $file) {
                $filename = $execbuilddir . '/' . $file['filename'];
                $content = base64_decode($file['content']);
                file_put_contents($filename, $content);
                if ($file['is_executable']) {
                    chmod($filename, 0755);
                }
                $filesArray[] = [
                    'hash' => md5($content),
                    'filename' => $file['filename'],
                    'is_executable' => $file['is_executable'],
                ];
            }
            unset($files);
            uasort($filesArray, fn (array $a, array $b) => strcmp($a['filename'], $b['filename']));
            $computedHash = md5(
                join(
                    array_map(
                        fn ($file) => $file['hash'] . $file['filename'] . $file['is_executable'],
                        $filesArray
                    )
                )
            );
            if ($hash !== $computedHash) {
                return [null, "Unexpected hash ($computedHash), expected hash: $hash", null];
            }

            $do_compile = true;
            if (!file_exists($execbuildpath)) {
                if (file_exists($execrunpath)) {
                    // 'run' already exists, 'build' does not => don't compile anything
                    logmsg(LOG_DEBUG, "'run' exists without 'build', we are done.");
                    $do_compile = false;
                } else {
                    // detect lang and write build file
                    $buildscript = "#!/bin/sh\n\n";
                    $execlang = false;
                    $source = "";
                    $unescapedSource = "";
                    foreach ($this->langexts as $lang => $langext) {
                        if (($handle = opendir($execbuilddir)) === false) {
                            $this->disable('judgehost', 'hostname', $this->myhost, "Could not open $execbuilddir");
                        }
                        while (($file = readdir($handle)) !== false) {
                            $ext = pathinfo($file, PATHINFO_EXTENSION);
                            if (in_array($ext, $langext)) {
                                $execlang = $lang;
                                $unescapedSource = $file;
                                $source = dj_escapeshellarg($unescapedSource);
                                break;
                            }
                        }
                        closedir($handle);
                        if ($execlang !== false) {
                            break;
                        }
                    }
                    if ($execlang === false) {
                        return [null, "executable must either provide an executable file named 'build' or a C/C++/Java or Python file.", null];
                    }
                    switch ($execlang) {
                        case 'c':
                            $buildscript .= "gcc -Wall -O2 -std=gnu11 $source -o run -lm\n";
                            break;
                        case 'cpp':
                            $buildscript .= "g++ -Wall -O2 -std=gnu++20 $source -o run\n";
                            break;
                        case 'java':
                            $buildscript .= "javac -cp . -d . $source\n";
                            $buildscript .= "echo '#!/bin/sh' > run\n";
                            // no main class detection here
                            $buildscript .= "echo 'COMPARE_DIR=\$(dirname \"\$0\")' >> run\n";
                            $mainClass = basename($unescapedSource, '.java');
                            // Note: since the $@ is within single quotes, we do not need to double escape it.
                            $buildscript .= "echo 'java -cp \"\$COMPARE_DIR\" $mainClass \"\$@\"' >> run\n";
                            $buildscript .= "chmod +x run\n";
                            break;
                        case 'py':
                            $buildscript .= "echo '#!/bin/sh' > run\n";
                            $buildscript .= "echo 'COMPARE_DIR=\$(dirname \"\$0\")' >> run\n";
                            // Note: since the $@ is within single quotes, we do not need to double escape it.
                            $buildscript .= "echo 'python3 \"\$COMPARE_DIR/$source\" \"\$@\"' >> run\n";
                            $buildscript .= "chmod +x run\n";
                            break;
                    }
                    if (file_put_contents($execbuildpath, $buildscript) === false) {
                        $this->disable('judgehost', 'hostname', $this->myhost, "Could not write file 'build' in $execbuilddir");
                    }
                    chmod($execbuildpath, 0755);
                }
            } elseif (!is_executable($execbuildpath)) {
                return [null, "Invalid executable, file 'build' exists but is not executable.", null];
            }

            if ($do_compile) {
                logmsg(LOG_DEBUG, "Building executable in $execdir, under 'build/'");

                putenv('SCRIPTTIMELIMIT=' . $this->djconfigGetValue('script_timelimit'));
                putenv('SCRIPTMEMLIMIT=' . $this->djconfigGetValue('script_memory_limit'));
                putenv('SCRIPTFILELIMIT=' . $this->djconfigGetValue('script_filesize_limit'));

                if (!$this->runCommandSafe([LIBJUDGEDIR . '/build_executable.sh', $execdir])) {
                    return [null, "Failed to build executable in $execdir.", "$execdir/build.log"];
                }
                chmod($execrunpath, 0755);
            }
            if ($combined_run_compare) {
                if (!is_file($execrunpath) || !is_executable($execrunpath)) {
                    return [null, "Invalid build file, must produce an executable file 'run'.", null];
                }
                # For combined run and compare (i.e. for interactive problems), we
                # need to wrap the jury provided 'run' script with 'runpipe' to
                # handle the bidirectional communication.  First 'run' is renamed to
                # 'runjury', and then replaced by the script below, which runs the
                # team submission and runjury programs and connects their pipes.
                $runscript = file_get_contents(LIBJUDGEDIR . '/run-interactive.sh');
                if (rename($execrunpath, $execrunjurypath) === false) {
                    $this->disable('judgehost', 'hostname', $this->myhost, "Could not move file 'run' to 'runjury' in $execbuilddir");
                }
                if (file_put_contents($execrunpath, $runscript) === false) {
                    $this->disable('judgehost', 'hostname', $this->myhost, "Could not write file 'run' in $execbuilddir");
                }
                chmod($execrunpath, 0755);
            }

            if (!is_file($execrunpath) || !is_executable($execrunpath)) {
                return [null, "Invalid build file, must produce an executable file 'run'.", null];
            }

            // Create file to mark executable successfully deployed.
            touch($execdeploypath);
        }

        return [$execrunpath, null, null];
    }

    private function registerJudgehost(): void
    {
        $endpoint = &$this->endpoint;

        // Only try to register every 30s.
        $now = time();
        if ($now - $endpoint['last_attempt'] < 30) {
            $endpoint['waiting'] = true;
            return;
        }
        $endpoint['last_attempt'] = $now;

        logmsg(LOG_NOTICE, "Registering judgehost on endpoint " . $this->endpoint['id'] . ": " . $endpoint['url']);
        $this->endpoint['ch'] = $this->setupCurlHandle($endpoint['user'], $endpoint['pass']);

        // Create directory where to test submissions
        $workdirpath = JUDGEDIR . "/$this->myhost/endpoint-" . $this->endpoint['id'];
        if (!$this->runCommandSafe(['mkdir', '-p', "$workdirpath/testcase"])) {
            error("Could not create $workdirpath");
        }
        chmod("$workdirpath/testcase", 0700);

        // Auto-register judgehost.
        // If there are any unfinished judgings in the queue in my name,
        // they have and will not be finished. Give them back.
        $unfinished = $this->request('judgehosts', 'POST', ['hostname' => urlencode($this->myhost)], false);
        if ($unfinished === null) {
            logmsg(LOG_WARNING, "Registering judgehost on endpoint " . $this->endpoint['id'] . " failed.");
        } else {
            $unfinished = dj_json_decode($unfinished);
            foreach ($unfinished as $jud) {
                $workdir = $this->judgingDirectory($workdirpath, $jud);
                @chmod($workdir, 0700);
                logmsg(LOG_WARNING, "Found unfinished judging with jobid " . $jud['jobid'] .
                    " in my name; given back unfinished runs from me.");
            }
        }
    }

    private function disable(
        string  $kind,
        string  $idcolumn,
        mixed   $id,
        string  $description,
        ?int    $judgeTaskId = null,
        ?string $extra_log = null
    ): void {
        $disabled = dj_json_encode(['kind' => $kind, $idcolumn => $id]);
        $judgehostlog = $this->readJudgehostLog();
        if (isset($extra_log)) {
            $judgehostlog .= "\n\n"
                . "--------------------------------------------------------------------------------"
                . "\n\n"
                . $extra_log;
        }
        $args = 'description=' . urlencode($description) .
            '&judgehostlog=' . urlencode(base64_encode($judgehostlog)) .
            '&disabled=' . urlencode($disabled) .
            '&hostname=' . urlencode($this->myhost);
        if (isset($judgeTaskId)) {
            $args .= '&judgetaskid=' . urlencode((string)$judgeTaskId);
        }

        $error_id = $this->request('judgehosts/internal-error', 'POST', $args);
        logmsg(LOG_ERR, "=> internal error " . $error_id);
    }

    /**
     * @return MetaData
     */
    private function readMetadata(string $filename): ?array
    {
        if (!is_readable($filename)) {
            return null;
        }

        // Don't quite treat it as YAML, but simply key/value pairs.
        $contents = explode("\n", dj_file_get_contents($filename));
        $res = [];
        foreach ($contents as $line) {
            if (str_contains($line, ":")) {
                [$key, $value] = explode(":", $line, 2);
                $res[$key] = trim($value);
            }
        }

        return $res;
    }

    /**
     * Tear down the chroot environment of the last workdir, if any.
     * Resets $this->lastWorkdir so the same chroot is never stopped twice.
     */
    private function maybeCleanupJudging(): void
    {
        if ($this->lastWorkdir === null) {
            return;
        }
        $workdir = $this->lastWorkdir;
        $this->lastWorkdir = null;

        // revoke readablity for domjudge-run user to this workdir
        chmod($workdir, 0700);

        // destroy chroot environment
        logmsg(LOG_INFO, "  🔓 Executing chroot script: '" . self::CHROOT_SCRIPT . " stop'");
        if (!$this->runCommandSafe([LIBJUDGEDIR . '/' . self::CHROOT_SCRIPT, 'stop'], $retval, cwd: $workdir)) {
            logmsg(LOG_ERR, "chroot script exited with exitcode $retval");
            $this->disable('judgehost', 'hostname', $this->myhost, "chroot script exited with exitcode $retval on $this->myhost");
            // Just continue here: even though we might continue a current
            // compile/test-run cycle, we don't know whether we're in one here,
            // and worst case, the chroot script will fail the next time when
            // starting.
        }

        // Evict all contents of the workdir from the kernel fs cache
        if (!$this->runCommandSafe([LIBJUDGEDIR . '/evict', '-x', $workdir])) {
            warning("evict script failed, continuing gracefully");
        }
    }

    /**
     * @param JudgeTask $judgeTask
     * @param array{script_timelimit: int, script_memory_limit: int, language_extensions: array<string>, filter_compiler_files: bool, hash: string} $compile_config
     */
    private function compile(
        array   $judgeTask,
        string  $workdir,
        string  $workdirpath,
        array   $compile_config,
        ?string $daemonid,
        int     $output_storage_limit
    ): bool {
        // Reuse compilation if it already exists.
        if (file_exists("$workdir/compile.success")) {
            return true;
        }

        // Verify compile and runner versions.
        $judgeTaskId = $judgeTask['judgetaskid'];
        $version_verification = dj_json_decode($this->request('judgehosts/get_version_commands/' . $judgeTaskId, 'GET'));
        if (isset($version_verification['compiler_version_command']) || isset($version_verification['runner_version_command'])) {
            logmsg(LOG_INFO, "  📋 Verifying versions.");
            $versions = [];
            $version_output_file = $workdir . '/version_check.out';
            $version_tmp_file = $workdir . '/version_check.tmp';
            $args = 'hostname=' . urlencode($this->myhost);
            foreach (['compiler', 'runner'] as $type) {
                if (isset($version_verification[$type . '_version_command'])) {
                    if (file_exists($version_output_file)) {
                        unlink($version_output_file);
                    }
                    if (file_exists($version_tmp_file)) {
                        unlink($version_tmp_file);
                    }

                    $vcscript_content = $version_verification[$type . '_version_command'];
                    $vcscript = tempnam(TMPDIR, 'version_check-');
                    file_put_contents($vcscript, $vcscript_content);
                    chmod($vcscript, 0755);

                    $retval = 0;
                    $this->runCommandSafe([LIBJUDGEDIR . "/version_check.sh", $vcscript, $workdir], $retval);
                    unlink($vcscript);

                    $versionOutput = is_readable($version_output_file) ? file_get_contents($version_output_file) : false;
                    $versions[$type] = $versionOutput !== false ? trim($versionOutput) : '';
                    if ($retval !== 0) {
                        if ($versions[$type] === '' && is_readable($version_tmp_file)) {
                            $tmpOutput = file_get_contents($version_tmp_file);
                            $versions[$type] = $tmpOutput !== false ? trim($tmpOutput) : '';
                        }
                        alert('error');
                        $description = "Getting $type version failed with exit code $retval on $this->myhost";
                        logmsg(LOG_ERR, $description);
                        $this->disable(
                            'judgehost',
                            'hostname',
                            $this->myhost,
                            $description,
                            $judgeTaskId,
                            $versions[$type] !== '' ? $versions[$type] : null
                        );
                        return false;
                    }
                }
                if (isset($versions[$type])) {
                    $args .= "&$type=" . urlencode(base64_encode($versions[$type]));
                }
            }

            $result = $this->request('judgehosts/check_versions/' . $judgeTaskId, 'PUT', $args, false);
            if ($result === null) {
                // Version mismatch or other error; server handles cleanup, just abort here.
                return false;
            }
        }

        // Get the source code from the DB and store in local file(s).
        $url = sprintf('judgehosts/get_files/source/%s/%s', $judgeTask['contestid'], $judgeTask['submitid']);
        $sources = $this->request($url, 'GET');
        $sources = dj_json_decode($sources);
        $files = [];
        $hasFiltered = false;
        foreach ($sources as $source) {
            $srcfile = "$workdir/compile/$source[filename]";
            $file = $source['filename'];
            if ($compile_config['filter_compiler_files']) {
                $picked = false;
                foreach ($compile_config['language_extensions'] as $extension) {
                    $extensionLength = strlen($extension);
                    if (substr($file, -$extensionLength) === $extension) {
                        $files[] = $file;
                        $picked = true;
                        break;
                    }
                }
                if (!$picked) {
                    $hasFiltered = true;
                }
            } else {
                $files[] = $file;
            }
            if (file_put_contents($srcfile, base64_decode($source['content'])) === false) {
                error("Could not create $srcfile");
            }
        }

        if (empty($files) && $hasFiltered) {
            // Note: It may be tempting to assume that this codepath can be never
            // reached since we prevent these submissions from being submitted both
            // via command line and the web interface. However, the code path can
            // be triggered when the filtering is activated between submission and
            // rejudge.
            $message = 'No files with allowed extensions found to pass to compiler. Allowed extensions: '
                . implode(', ', $compile_config['language_extensions']);
            $args = 'compile_success=0' .
                '&output_compile=' . urlencode(base64_encode($message));

            $url = sprintf('judgehosts/update-judging/%s/%s', urlencode($this->myhost), urlencode((string)$judgeTask['judgetaskid']));
            $this->request($url, 'PUT', $args);

            // Revoke readablity for domjudge-run user to this workdir.
            chmod($workdir, 0700);
            logmsg(LOG_NOTICE, "Submission $judgeTask[submitid], task $judgeTask[judgetaskid]: compile error");
            return false;
        }

        if (count($files) == 0) {
            error("No submission files could be downloaded.");
        }

        [$execrunpath, $error] = $this->fetchExecutable(
            $workdirpath,
            'compile',
            $judgeTask['compile_script_id'],
            $compile_config['hash'],
            $judgeTask['judgetaskid']
        );
        if (isset($error)) {
            return false;
        }

        // Compile the program.
        $compile_command_parts = [LIBJUDGEDIR . '/compile.sh'];
        if (isset($daemonid)) {
            $compile_command_parts[] = '-n';
            $compile_command_parts[] = $daemonid;
        }
        array_push($compile_command_parts, $execrunpath, $workdir, ...$files);
        // Note that the $retval is handled further down after reading/writing metadata.
        $this->runCommandSafe($compile_command_parts, $retval, log_nonzero_exitcode: false);

        $compile_output = '';
        if (is_readable($workdir . '/compile.out')) {
            $compile_output = dj_file_get_contents($workdir . '/compile.out', 50000);
        }
        if (empty($compile_output) && is_readable($workdir . '/compile.tmp')) {
            $compile_output = dj_file_get_contents($workdir . '/compile.tmp', 50000);
        }

        // Try to read metadata from file
        $metadata = $this->readMetadata($workdir . '/compile.meta');
        if (isset($metadata['internal-error'])) {
            alert('error');
            $internalError = $metadata['internal-error'];
            $compile_output .= "\n--------------------------------------------------------------------------------\n\n" .
                "Internal errors reported:\n" . $internalError;

            $diskSpacePattern = '/no space left on device/i';
            $isDiskSpaceError = preg_match($diskSpacePattern, $internalError) ||
                preg_match($diskSpacePattern, $compile_output);

            if ($isDiskSpaceError) {
                $free_space = disk_free_space(JUDGEDIR);
                $free_abs = $free_space !== false
                    ? sprintf("%01.2fGB", $free_space / (1024 * 1024 * 1024))
                    : 'unknown';
                $description = "Out of disk space during compilation on $this->myhost ($free_abs free). " .
                    "Clean up or increase 'diskspace_error' threshold.";
                $this->disable('judgehost', 'hostname', $this->myhost, $description, $judgeTask['judgetaskid'], $compile_output);
            } elseif (str_starts_with($internalError, 'compile script: ')) {
                $internalError = preg_replace('/^compile script: /', '', $internalError);
                $description = "The compile script returned an error: $internalError";
                $this->disable('compile_script', 'compile_script_id', $judgeTask['compile_script_id'], $description, $judgeTask['judgetaskid'], $compile_output);
            } else {
                $description = "Running compile.sh caused an error/crash: $internalError";
                // Note we are disabling the judgehost in this case since it's
                // likely an error intrinsic to this judgehost's setup, e.g.
                // missing cgroups.
                $this->disable('judgehost', 'hostname', $this->myhost, $description, $judgeTask['judgetaskid'], $compile_output);
            }
            logmsg(LOG_ERR, $description);

            return false;
        }
        /** @var MetaData_Generic $metadata */

        // What does the exitcode mean?
        if (!isset($this->EXITCODES[$retval])) {
            alert('error');
            $description = "Unknown exitcode from compile.sh for $judgeTask[submitid]: $retval";
            logmsg(LOG_ERR, $description);
            $this->disable('compile_script', 'compile_script_id', $judgeTask['compile_script_id'], $description, $judgeTask['judgetaskid'], $compile_output);

            return false;
        }

        logmsg(LOG_INFO, "  💻 Compilation: ($files[0]) '" . $this->EXITCODES[$retval] . "'");
        $compile_success = ($this->EXITCODES[$retval] === 'correct');

        // Pop the compilation result back into the judging table.
        $args = 'compile_success=' . $compile_success .
            '&output_compile=' . urlencode($this->restEncodeFile($workdir . '/compile.out', $output_storage_limit)) .
            '&compile_metadata=' . urlencode($this->restEncodeFile($workdir . '/compile.meta', false));
        if (isset($metadata['entry_point'])) {
            $args .= '&entry_point=' . urlencode($metadata['entry_point']);
        }

        $url = sprintf('judgehosts/update-judging/%s/%s', urlencode($this->myhost), urlencode((string)$judgeTask['judgetaskid']));
        $this->request($url, 'PUT', $args);

        // Compile error: our job here is done.
        if (!$compile_success) {
            return false;
        }

        touch("$workdir/compile.success");

        return true;
    }

    /**
     * @param JudgeTask $judgeTask
     */
    private function compileAndRunSubmission(array $judgeTask, string $workdirpath): bool
    {
        $startTime = microtime(true);

        $compile_config = dj_json_decode($judgeTask['compile_config']);
        $run_config = dj_json_decode($judgeTask['run_config']);
        $compare_config = dj_json_decode($judgeTask['compare_config']);

        // Set configuration variables for shell scripts (compile.sh, build_executable.sh, etc.)
        // TODO: Consider folding compile.sh into judgedaemon (like compare script execution)
        // to pass these values directly via CLI args instead of environment variables.
        putenv('CREATE_WRITABLE_TEMP_DIR=' . (CREATE_WRITABLE_TEMP_DIR ? '1' : ''));
        putenv('SCRIPTTIMELIMIT=' . $compile_config['script_timelimit']);
        putenv('SCRIPTMEMLIMIT=' . $compile_config['script_memory_limit']);
        putenv('SCRIPTFILELIMIT=' . $compile_config['script_filesize_limit']);
        putenv('MEMLIMIT=' . $run_config['memory_limit']);
        if ($run_config['entry_point'] !== null) {
            putenv('ENTRY_POINT=' . $run_config['entry_point']);
        } else {
            putenv('ENTRY_POINT');
        }
        $output_storage_limit = (int)$this->djconfigGetValue('output_storage_limit');

        $workdir = $this->judgingDirectory($workdirpath, $judgeTask);
        $compile_success = $this->compile($judgeTask, $workdir, $workdirpath, $compile_config, $this->options['daemonid'] ?? null, $output_storage_limit);
        if (!$compile_success) {
            return false;
        }

        // TODO: How do we plan to handle these?
        $overshoot = $this->djconfigGetValue('timelimit_overshoot');

        // Check whether we have received an exit signal (but not a graceful exit signal).
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
        if ($this->exitsignalled && !$this->gracefulexitsignalled) {
            logmsg(LOG_NOTICE, "Received HARD exit signal, aborting current judging.");

            // Make sure the domserver knows that we didn't finish this judging.
            $unfinished = $this->request('judgehosts', 'POST', ['hostname' => urlencode($this->myhost)]);
            $unfinished = dj_json_decode($unfinished);
            foreach ($unfinished as $jud) {
                logmsg(LOG_WARNING, "Aborted judging task " . $jud['judgetaskid'] .
                    " due to signal");
            }
            return false;
        }

        return $this->runTestcase($judgeTask, $workdir, $workdirpath, $run_config, $compare_config, $output_storage_limit, $overshoot, $startTime);
    }

    /**
     * Determine the verdict based on program and compare metadata.
     *
     * This is a pure function that contains the core verdict determination logic,
     * extracted to allow unit testing without filesystem/process dependencies.
     */
    public function determineVerdict(VerdictInput $input): Verdict
    {
        // Check for compare script timeout first
        if ($input->compareTimedOut) {
            return Verdict::COMPARE_ERROR;
        }

        // Validate compare script returned a valid exitcode
        if ($input->compareExitcode !== self::COMPARE_EXITCODE_CORRECT && $input->compareExitcode !== self::COMPARE_EXITCODE_WRONG_ANSWER) {
            return Verdict::COMPARE_ERROR;
        }

        // For interactive problems with combined run/compare scripts, a WA from the
        // validator may override TLE and RTE if the validator exited first.
        if ($input->combinedRunCompare
            && $input->compareMeta->validatorExitedFirst
            && $input->compareMeta->exitcode === (string)self::COMPARE_EXITCODE_WRONG_ANSWER) {
            return Verdict::WRONG_ANSWER;
        }

        // Check for timelimit
        if ($input->programMeta->hasTimelimitExceeded()) {
            return Verdict::TIMELIMIT;
        }

        // Check for non-zero exit code (run error)
        if ($input->programMeta->hasRunError()) {
            return Verdict::RUN_ERROR;
        }

        // Check for output limit exceeded
        if ($input->programMeta->hasStdoutTruncated()) {
            return Verdict::OUTPUT_LIMIT;
        }

        // Check compare script result
        if ($input->compareExitcode === self::COMPARE_EXITCODE_CORRECT) {
            return Verdict::CORRECT;
        }

        // exitcode === COMPARE_EXITCODE_WRONG_ANSWER means wrong answer
        if (!$input->combinedRunCompare && $input->programOutSize === 0) {
            return Verdict::NO_OUTPUT;
        }
        return Verdict::WRONG_ANSWER;
    }

    /**
     * Get appropriate message to log to system.out based on verdict.
     */
    private function getVerdictMessage(
        Verdict $verdict,
        ProgramMetadata $programMeta,
        CompareMetadata $compareMeta,
        bool $combinedRunCompare,
        int $filelimit
    ): ?string {
        return match ($verdict) {
            Verdict::CORRECT => "Correct!",
            Verdict::WRONG_ANSWER => $this->getWrongAnswerMessage($programMeta, $compareMeta, $combinedRunCompare),
            Verdict::TIMELIMIT => "Timelimit exceeded.",
            Verdict::RUN_ERROR => "Non-zero exitcode " . $programMeta->exitcode,
            Verdict::OUTPUT_LIMIT => "Output limit exceeded: " . $programMeta->stdoutBytes
                . " bytes more than the limit of " . ($filelimit * 1024) . " bytes",
            Verdict::NO_OUTPUT => "Program produced no output.",
            default => null,
        };
    }

    /**
     * Get appropriate message for wrong answer verdict, including any override info.
     */
    private function getWrongAnswerMessage(ProgramMetadata $programMeta, CompareMetadata $compareMeta, bool $combinedRunCompare): string
    {
        $prefix = '';
        if ($combinedRunCompare && $compareMeta->validatorExitedFirst) {
            if ($programMeta->hasTimelimitExceeded()) {
                $prefix = "Timelimit exceeded, but validator exited first with WA.";
            } elseif ($programMeta->hasRunError()) {
                $prefix = "Non-zero exitcode " . $programMeta->exitcode . ", but validator exited first with WA.";
            }
        }
        return $prefix . (empty($prefix) ? "" : " ") . "Wrong answer!";
    }

    /**
     * @param array{cpu: array{0: float, 1: float}, wall: array{0: float, 1: float}} $timelimit
     * @param RunConfig $run_config
     * @param CompareConfig $compare_config
     */
    private function testcaseRunInternal(
        string $input,
        string $output,
        array $timelimit,
        string $passdir,
        string $run_runpath,
        bool $combined_run_compare,
        string $compare_runpath,
        ?string $compare_args,
        array $run_config,
        array $compare_config,
        ?int $judgetaskid = null
    ) : Verdict {
        // Record some state so that we can properly reset it later in the finally block
        $oldCwd = getcwd();
        if ($oldCwd === false) {
            $message = "Failed recording current working directory.";
            $this->disable('judgehost', 'hostname', $this->myhost, $message);
            logmsg(LOG_ERR, $message);
            return Verdict::INTERNAL_ERROR;
        }
        $oldTmpDir = getenv('TMPDIR');
        $oldVerbose = getenv('VERBOSE');
        $resourceInfo = null;
        $realWorkdir = null;

        try {
            if (!is_readable($input)) {
                logmsg(LOG_WARNING, "Test input not found at '$input'.");
                return Verdict::INTERNAL_ERROR;
            }
            if (!is_readable($output)) {
                logmsg(LOG_WARNING, "Test output not found at '$output'.");
                return Verdict::INTERNAL_ERROR;
            }
            if (!is_dir($passdir) || !is_writable($passdir) || !is_executable($passdir)) {
                logmsg(LOG_WARNING, "Pass directory '$passdir' not found or not writable/executable.");
                return Verdict::INTERNAL_ERROR;
            }

            $realWorkdir = realpath($passdir);
            $prefix = '/' . basename(dirname($realWorkdir)) . '/' . basename($realWorkdir);
            if (!chdir($realWorkdir)) {
                logmsg(LOG_WARNING, "Could not chdir to '$realWorkdir'.");
                return Verdict::INTERNAL_ERROR;
            }
            if (!chmod($realWorkdir, 0755)) {
                logmsg(LOG_WARNING, "Could not chmod '$realWorkdir' to 0755.");
                return Verdict::INTERNAL_ERROR;
            }

            if (is_dir("$realWorkdir/execdir") && !chmod("$realWorkdir/execdir", 0755)) {
                logmsg(LOG_WARNING, "Could not chmod '$realWorkdir/execdir' to 0755.");
                return Verdict::INTERNAL_ERROR;
            }

            $program = "execdir/program";
            if (!is_executable($program)) {
                logmsg(LOG_WARNING, "Program '$program' not found or not executable, our current path is: " . getcwd());
                return Verdict::INTERNAL_ERROR;
            }
            if (!is_executable($run_runpath)) {
                logmsg(LOG_WARNING, "Run script '$run_runpath' not found or not executable.");
                return Verdict::INTERNAL_ERROR;
            }
            if (!$combined_run_compare && !is_executable($compare_runpath)) {
                logmsg(LOG_WARNING, "Compare script '$compare_runpath' not found or not executable.");
                return Verdict::INTERNAL_ERROR;
            }

            foreach ([
                         'system.out',                   # Judging system output (info/debug/error)
                         'program.out',  'program.err',  # Program output and stderr (for extra information)
                         'program.meta', 'runguard.err', # Metadata and runguard stderr
                         'compare.meta', 'compare.err'   # Compare runguard metadata and stderr
                     ] as $file) {
                if (!touch($file)) {
                    logmsg(LOG_WARNING, "Could not create '$file'.");
                    return Verdict::INTERNAL_ERROR;
                }
            }

            logmsg(LOG_DEBUG, "setting up testing (chroot) environment");

            if (!copy($input, "$realWorkdir/testdata.in")) {
                logmsg(LOG_WARNING, "Could not copy '$input' to '$realWorkdir/testdata.in'.");
                return Verdict::INTERNAL_ERROR;
            }
            // Restrict testdata.in while the submission runs so domjudge-run
            // cannot read secret interactor input directly inside the chroot.
            if (!chmod("$realWorkdir/testdata.in", 0600)) {
                logmsg(LOG_WARNING, "Could not chmod '$realWorkdir/testdata.in' to 0600.");
                return Verdict::INTERNAL_ERROR;
            }

            foreach (['bin', 'dj-bin', 'dev'] as $dir) {
                $actualDir = '../../' . $dir;
                if (!is_dir($actualDir)) {
                    if (!mkdir($actualDir, 0711, true)) {
                        logmsg(LOG_WARNING, "Could not create '$actualDir'.");
                        return Verdict::INTERNAL_ERROR;
                    }
                }
            }

            // Support for interactive problems
            if ($combined_run_compare) {
                if (!copy(BINDIR . '/runpipe', "../../dj-bin/runpipe")) {
                    logmsg(LOG_WARNING, "Could not copy 'runpipe' to '../../dj-bin/runpipe'.");
                    return Verdict::INTERNAL_ERROR;
                }
                if (!chmod("../../dj-bin/runpipe", 0755)) {
                    logmsg(LOG_WARNING, "Could not chmod '../../dj-bin/runpipe' to 0755.");
                    return Verdict::INTERNAL_ERROR;
                }
            }

            // If we need to create a writable temp directory, do so
            if (CREATE_WRITABLE_TEMP_DIR) {
                putenv("TMPDIR=$prefix/write_tmp");
                if (!is_dir("$realWorkdir/write_tmp")) {
                    $oldumask = umask(0);
                    if (!mkdir("$realWorkdir/write_tmp", 0777, true)) {
                        umask($oldumask);
                        $message = "Could not create '$realWorkdir/write_tmp'.";
                        $this->disable('judgehost', 'hostname', $this->myhost, $message);
                        logmsg(LOG_ERR, $message);
                        return Verdict::INTERNAL_ERROR;
                    }
                    umask($oldumask);
                    $permissions = substr(sprintf('%o', fileperms("$realWorkdir/write_tmp")), -4);
                    if ($permissions !== '0777') {
                        $message = "Incorrect permissions of newly created folder '$realWorkdir/write_tmp', '$permissions' vs '0777'.";
                        $this->disable('judgehost', 'hostname', $this->myhost, $message);
                        logmsg(LOG_ERR, $message);
                        return Verdict::INTERNAL_ERROR;
                    }
                }
            }

            logmsg(LOG_DEBUG, "Running program");
            $run_args = [
                $run_runpath,
                'testdata.in', 'program.out'
            ];
            // Ensure feedback/ exists (in multi-pass problems it may already have been
            // copied from the previous pass) and restrict it to 0700 while the submission
            // runs so domjudge-run cannot read interactive validator output or prior-pass files.
            if (!is_dir("$realWorkdir/feedback") && !mkdir("$realWorkdir/feedback", 0700, true)) {
                logmsg(LOG_WARNING, "Could not create '$realWorkdir/feedback'.");
                return Verdict::INTERNAL_ERROR;
            }
            if (!chmod("$realWorkdir/feedback", 0700)) {
                logmsg(LOG_WARNING, "Could not chmod '$realWorkdir/feedback' to 0700.");
                return Verdict::INTERNAL_ERROR;
            }

            if ($combined_run_compare) {
                // A combined run and compare script may now already need the
                // feedback directory, and perhaps access to the test answers (but
                // only the original that lives outside the chroot).
                array_push($run_args, "$output", 'compare.meta', 'feedback');
            }

            $cpu_limit = implode(':', $timelimit['cpu']);
            $wall_limit = implode(':', $timelimit['wall']);

            $proclimit = (int)$run_config['process_limit'];
            $memlimit = (int)$run_config['memory_limit'];
            $filelimit = (int)$run_config['output_limit'];
            $debug = getenv('DEBUG');
            $runuser = $this->runuser;
            $rungroup = $this->rungroup;

            if ($debug) {
                putenv('VERBOSE=7');
            }

            $gainroot = ['sudo', '-n'];
            $cpuset = is_null($this->daemonid) ? [] : ['-P', $this->daemonid];

            $runguard_args = [BINDIR . "/runguard"];
            if (CREATE_WRITABLE_TEMP_DIR) {
                $runguard_args[] = '-V';
                $runguard_args[] = "TMPDIR=$prefix/write_tmp";
            }
            if ($debug) {
                $runguard_args[] = '-v';
                $runguard_args[] = '-V';
                $runguard_args[] = "DEBUG=$debug";
            }

            $run_args = array_merge(
                $run_args,
                $gainroot,
                $runguard_args,
                $cpuset,
                [
                    '-r', "$realWorkdir/../../",
                    "--nproc=$proclimit",
                    "--no-core",
                    "--streamsize=$filelimit",
                    "--user=$runuser",
                    "--group=$rungroup",
                    "--walltime=$wall_limit",
                    "--cputime=$cpu_limit",
                    "--memsize=$memlimit",
                    "--filesize=$filelimit",
                    "--stderr=program.err",
                    "--outmeta=program.meta",
                    "--",
                    "$prefix/execdir/program",
                ]
            );

            $this->runCommandSafe($run_args, $exitcode, log_nonzero_exitcode: false, stderr_target: "runguard.err");

            if (CREATE_WRITABLE_TEMP_DIR) {
                // Revoke access to the TMPDIR as security measure. Take back
                // everything the submission created in it, not just the
                // directory itself, so that we can remove it again later.
                $writeTmpPath = "$realWorkdir/write_tmp";
                if (is_dir($writeTmpPath)) {
                    if (!$this->runCommandSafe(array_merge($gainroot, [
                        'chown', '-R', posix_getpwuid(posix_geteuid())['name'] . ":", $writeTmpPath
                    ]))) {
                        logmsg(LOG_WARNING, "Could not chown '$writeTmpPath' to us");
                        return Verdict::INTERNAL_ERROR;
                    }
                    // go=: revoke all group and other permissions.
                    if (!$this->chmodRecursive($writeTmpPath, 0, 0077)) {
                        logmsg(LOG_WARNING, "Could not chmod '$writeTmpPath' to go=");
                        return Verdict::INTERNAL_ERROR;
                    }
                }
            }

            $scripttimelimit = (string)$compare_config['script_timelimit'];

            if (!$combined_run_compare) {
                logmsg(LOG_DEBUG, "Comparing output");

                if (!chmod("$realWorkdir/testdata.in", 0644)) {
                    logmsg(LOG_WARNING, "Could not chmod '$realWorkdir/testdata.in' to 0644.");
                    return Verdict::INTERNAL_ERROR;
                }

                if (!copy($output, "$realWorkdir/testdata.out")) {
                    logmsg(LOG_WARNING, "Could not copy '$output' to '$realWorkdir/testdata.out'.");
                    return Verdict::INTERNAL_ERROR;
                }

                logmsg(LOG_DEBUG, "Starting compare script '" . $compare_runpath ."'");

                // We need to set permissions explicitly for two reasons:
                // `umask` might block them from being 0777, and for multi-pass problems there is the implicit contract
                // of keeping files around between passes. This is ugly, but what the spec currently dictates.
                // Restore group/other access on feedback/ itself (locked to 0700 while the submission ran),
                // then add go+w (0022) recursively so the compare script (running as a different user) can write here.
                if (!chmod("$realWorkdir/feedback", 0777)) {
                    logmsg(LOG_WARNING, "Could not chmod 'feedback' to 0777.");
                    return Verdict::INTERNAL_ERROR;
                }
                if (!$this->chmodRecursive("$realWorkdir/feedback", 0022, 0)) {
                    logmsg(LOG_WARNING, "Could not chmod 'feedback' to go+w.");
                    return Verdict::INTERNAL_ERROR;
                }

                $scriptmemlimit = (string)$compare_config['script_memory_limit'];
                $scriptfilelimit = (string)$compare_config['script_filesize_limit'];
                // TODO: Perhaps we should change this in the database to be an array of args?
                $orig_compare_args = [];
                if ($compare_args !== null && strlen($compare_args) > 0) {
                    $orig_compare_args = str_getcsv($compare_args, separator: ' ', escape: '');
                }

                $compare_args = array_merge(
                    $gainroot,
                    [BINDIR . "/runguard"],
                    $cpuset,
                    [
                        "--user=$runuser",
                        "--group=$rungroup",
                        "-m", $scriptmemlimit,
                        "-t", $scripttimelimit,
                        "-f", $scriptfilelimit,
                        "-s", $scriptfilelimit,
                        "--no-core",
                        "-M", "compare.meta",
                        "--",
                        $compare_runpath,
                        "testdata.in",
                        "testdata.out",
                        "feedback/",
                    ],
                    $orig_compare_args,
                );
                $this->runCommandSafe($compare_args, $exitcode, log_nonzero_exitcode: false, stdin_source: "program.out", stdout_target: "compare.tmp", stderr_target: "compare.err");
            }

            $this->runCommandSafe(
                array_merge(
                    $gainroot,
                    [
                        'chown',
                        '-R',
                        posix_getpwuid(posix_geteuid())['name'] . ":",
                        // Use original $passdir that's not rewritten by realpath()
                        // so it matches the sudoers file if it contains symlinks.
                        "$passdir/feedback"
                    ]
                )
            );

            // go-w: revoke the group- and other-write bits (0022) again.
            if (!$this->chmodRecursive("$realWorkdir/feedback", 0, 0022)) {
                logmsg(LOG_WARNING, "Could not chmod 'feedback' to go-w.");
                return Verdict::INTERNAL_ERROR;
            }

            // Make sure that feedback file exists, since we assume this later.
            logmsg(LOG_DEBUG, "$realWorkdir/feedback/judgemessage.txt");
            if (!touch("$realWorkdir/feedback/judgemessage.txt")) {
                logmsg(LOG_WARNING, "Could not create '$realWorkdir/feedback/judgemessage.txt'.");
                return Verdict::INTERNAL_ERROR;
            }

            if (is_readable("$realWorkdir/feedback/judgeerror.txt") && filesize("$realWorkdir/feedback/judgeerror.txt") > 0) {
                appendToFile("$realWorkdir/feedback/judgemessage.txt", "\n---------- output validator (error) messages ----------\n");
                appendToFile("$realWorkdir/feedback/judgemessage.txt", file_get_contents("$realWorkdir/feedback/judgeerror.txt"));
            }

            logmsg(LOG_DEBUG, "checking compare script exit status: $exitcode");
            $compare_tmp = is_readable("compare.tmp") ? file_get_contents("compare.tmp") : "";
            $compare_meta_ini = $this->readMetadata('compare.meta');
            $compareTimedOut = false;
            if (isset($compare_meta_ini['internal-error'])) {
                $this->handleMetaInternalError($judgetaskid, $compare_meta_ini);
                return Verdict::INTERNAL_ERROR;
            }
            /** @var MetaData_Compare $compare_meta_ini */
            logmsg(LOG_DEBUG, "parsed compare meta: " . var_export($compare_meta_ini, true));
            if (($compare_meta_ini['time-result'] ?? null) === 'timelimit') {
                $compareTimedOut = true;
                logmsg(LOG_ERR, sprintf("Comparing aborted after the script timelimit of %s seconds, compare script output:\n%s", $scripttimelimit, $compare_tmp));
            }

            // Append output validator stdout
            if ($compare_tmp !== '') {
                appendToFile("$realWorkdir/feedback/judgemessage.txt", "\n---------- output validator (stdout) messages ----------\n");
                appendToFile("$realWorkdir/feedback/judgemessage.txt", $compare_tmp);
            }
            $compare_err = is_readable("compare.err") ? file_get_contents("compare.err") : "";
            if ($compare_err !== '') {
                appendToFile("$realWorkdir/feedback/judgemessage.txt", "\n---------- output validator (stderr) messages ----------\n");
                appendToFile("$realWorkdir/feedback/judgemessage.txt", $compare_err);
            }

            if (!is_readable("program.meta")) {
                logmsg(LOG_ERR, "'program.meta' is not readable");
                return Verdict::INTERNAL_ERROR;
            }
            logmsg(LOG_DEBUG, "checking program exit status");
            $program_meta_ini = $this->readMetadata('program.meta');
            if (isset($program_meta_ini['internal-error'])) {
                $this->handleMetaInternalError($judgetaskid, $program_meta_ini);
                return Verdict::INTERNAL_ERROR;
            }
            /** @var MetaData_Program $program_meta_ini */
            logmsg(LOG_DEBUG, "parsed program meta: " . var_export($program_meta_ini, true));
            $resourceInfo = "\nruntime: "
                . $program_meta_ini['cpu-time'] . 's cpu, '
                . $program_meta_ini['wall-time'] . "s wall\n"
                . 'memory: ' . $program_meta_ini['memory-bytes'] . ' bytes';

            $programOutSize = filesize("program.out");
            $programMeta = ProgramMetadata::fromArray($program_meta_ini);
            $compareMeta = CompareMetadata::fromArray($compare_meta_ini);

            $verdictInput = new VerdictInput(
                programMeta: $programMeta,
                compareMeta: $compareMeta,
                compareExitcode: $exitcode,
                combinedRunCompare: $combined_run_compare,
                programOutSize: $programOutSize === false ? 0 : $programOutSize,
                compareTimedOut: $compareTimedOut,
            );
            $verdict = $this->determineVerdict($verdictInput);

            // Log appropriate message based on verdict
            $verdictMessage = $this->getVerdictMessage($verdict, $programMeta, $compareMeta, $combined_run_compare, $filelimit);
            if ($verdictMessage !== null) {
                appendToFile("system.out", $verdictMessage);
            }

            // Log compare errors
            if ($verdict === Verdict::COMPARE_ERROR && !$compareTimedOut) {
                logmsg(LOG_ERR, sprintf("Comparing failed with exitcode %d, compare script output:\n%s",
                    $exitcode, file_get_contents("$realWorkdir/feedback/judgemessage.txt")));
            }

            return $verdict;
        } finally {
            // Restore environment state safely, handling all error conditions
            if ($realWorkdir !== null && is_dir($realWorkdir)) {
                if ($resourceInfo !== null) {
                    appendToFile("$realWorkdir/system.out", $resourceInfo);
                }

                if (is_readable("$realWorkdir/runguard.err") && filesize("$realWorkdir/runguard.err") > 0) {
                    appendToFile("$realWorkdir/system.out", "\n********** runguard stderr follows **********\n");
                    appendToFile("$realWorkdir/system.out", file_get_contents("$realWorkdir/runguard.err"));
                }

                $runpipePath = dirname($realWorkdir, 2) . '/dj-bin/runpipe';
                if (file_exists($runpipePath)) {
                    unlink($runpipePath);
                }

                if (file_exists("$realWorkdir/testdata.in")) {
                    unlink("$realWorkdir/testdata.in");
                    if (is_readable($input)) {
                        symlink($input, "$realWorkdir/testdata.in");
                    }
                }

                if (file_exists("$realWorkdir/testdata.out")) {
                    unlink("$realWorkdir/testdata.out");
                    if (is_readable($output)) {
                        symlink($output, "$realWorkdir/testdata.out");
                    }
                }

                // Remove access to workdir for next runs
                chmod($realWorkdir, 0700);
            }

            // Restore TMPDIR environment variable
            if ($oldTmpDir === false) {
                putenv('TMPDIR');
            } elseif ($oldTmpDir !== null) {
                putenv("TMPDIR=$oldTmpDir");
            }

            // Restore VERBOSE environment variable
            if ($oldVerbose === false) {
                putenv('VERBOSE');
            } elseif ($oldVerbose !== null) {
                putenv("VERBOSE=$oldVerbose");
            }

            // Restore working directory
            if (is_dir($oldCwd)) {
                chdir($oldCwd);
            }
        }
    }

    /**
     * @param JudgeTask $judgeTask
     * @param RunConfig $run_config
     * @param CompareConfig $compare_config
     */
    private function runTestcase(
        array $judgeTask,
        string $workdir,
        string $workdirpath,
        array $run_config,
        array $compare_config,
        int $output_storage_limit,
        string $overshoot,
        float $startTime
    ): bool {
        logmsg(LOG_INFO, "  🏃 Running testcase $judgeTask[testcase_id]...");
        $testcasedir = $workdir . "/testcase" . sprintf('%05d', $judgeTask['testcase_id']);
        $tcfile = $this->fetchTestcase($workdirpath, $judgeTask['testcase_id'], $judgeTask['judgetaskid'], $judgeTask['testcase_hash']);
        if ($tcfile === null) {
            // error while fetching testcase
            return false;
        }

        // do the actual test-run
        $combined_run_compare = $compare_config['combined_run_compare'];
        [$run_runpath, $error] = $this->fetchExecutable(
            $workdirpath,
            'run',
            $judgeTask['run_script_id'],
            $run_config['hash'],
            $judgeTask['judgetaskid'],
            $combined_run_compare
        );
        if (isset($error)) {
            return false;
        }

        if ($combined_run_compare) {
            // set to empty string to signal that the run script also acts as
            // compare script
            $compare_runpath = '';
        } else {
            [$compare_runpath, $error] = $this->fetchExecutable(
                $workdirpath,
                'compare',
                $judgeTask['compare_script_id'],
                $compare_config['hash'],
                $judgeTask['judgetaskid']
            );
            if (isset($error)) {
                return false;
            }
        }

        $hardtimelimit = $run_config['time_limit']
            + overshoot_time($run_config['time_limit'], $overshoot)
            + $run_config['overshoot'];
        $timelimit = [
            'cpu' => [$run_config['time_limit'], $hardtimelimit],
            'wall' => [$run_config['time_limit'], $hardtimelimit],
        ];
        if ($combined_run_compare) {
            // This accounts for wall time spent in the validator. We may likely
            // want to make this configurable in the future. The current factor is
            // under the assumption that the validator has to do approximately the
            // same amount of work wall-time wise as the submission.
            $timelimit['wall'][1] *= 2;
        }

        $input = $tcfile['input'];
        $output = $tcfile['output'];
        $passLimit = $run_config['pass_limit'];
        if (!$this->resetTestcaseDirectory($testcasedir)) {
            error("Could not reset testcase result directory '$testcasedir'.");
        }

        // All of those are to help PHPStan, it seems to not see that they are defined in the loop
        // and the loop always runs as tpassLimit >= $passCnt.
        $score = "";
        $nextPass = false;
        $result = Verdict::INTERNAL_ERROR;
        $runtime = null;
        $keys = [
            'runresult', 'start_time', 'end_time', 'runtime', 'output_run',
            'output_error', 'output_system', 'metadata', 'output_diff',
            'hostname', 'testcasedir', 'compare_metadata'
        ];
        $new_judging_run = array_fill_keys($keys, '');
        // The details of every pass, as the run itself only keeps the last one.
        $passes = [];

        for ($passCnt = 1; $passCnt <= $passLimit; $passCnt++) {
            $passStartTime = microtime(true);
            $nextPass = false;
            if ($passLimit > 1) {
                logmsg(LOG_INFO, "    🔄 Running pass $passCnt...");
            }

            $passdir = $testcasedir . '/' . $passCnt;
            mkdir($passdir, 0755, true);

            // In multi-pass problems, all files in the feedback directory
            // are guaranteed to persist between passes, except `nextpass.in`.
            // So, we recursively copy the feedback directory for every pass
            // after the first (note that $passCnt starts at 1).
            if ($passCnt > 1) {
                $prevPassdir = $testcasedir . '/' . ($passCnt - 1) . '/feedback';
                $this->runCommandSafe(['cp', '-R', $prevPassdir, $passdir . '/']);
                $this->runCommandSafe(['rm', $passdir . '/feedback/nextpass.in']);
            }

            // Copy program with all possible additional files to testcase
            // dir. Use hardlinks to preserve space with big executables.
            $programdir = $passdir . '/execdir';
            if (!mkdir($programdir, 0755, true)) {
                error("Could not create directory '$programdir'");
            }

            // Use PHP-native hardlinks instead of forking 'cp -PRl' per file.
            $this->hardlinkRecursive("$workdir/compile", $programdir);

            $verdict = $this->testcaseRunInternal(
                $input,
                $output,
                $timelimit,
                $passdir,
                $run_runpath,
                $combined_run_compare,
                $compare_runpath,
                $compare_config['compare_args'],
                $run_config,
                $compare_config,
                $judgeTask['judgetaskid']
            );

            $result = str_replace('_', '-', strtolower($verdict->name));
            if ($result === 'internal-error') {
                // Don't disable anything as it's unclear how problematic the error is
                return false;
            }

            // Try to read metadata from file
            $runtime = null;
            $metadata = $this->readMetadata($passdir . '/program.meta');
            if (isset($metadata['internal-error'])) {
                // This should already be handled in `testcaseRunInternal`
                $this->handleMetaInternalError($judgeTask['judgetaskid'], $metadata);
                logmsg(LOG_ERR, "Encountered unhandled 'internal-error':" . $metadata['internal-error']);
                return false;
            }

            /** @var MetaData_Program $metadata */
            if (array_key_exists($metadata['time-used'], $metadata)) {
                $runtime = $metadata[$metadata['time-used']];
            }

            if ($result === 'compare-error') {
                $compareMeta = $this->readMetadata($passdir . '/compare.meta');
                if (isset($compareMeta['internal-error'])) {
                    logmsg(LOG_ERR, "Encountered unhandled 'internal-error':" . $compareMeta['internal-error']);
                }
                /** @var MetaData_Compare $compareMeta */
                $compareExitCode = $compareMeta['exitcode'];
                if ($combined_run_compare) {
                    logmsg(LOG_ERR, "comparing failed for combined run/compare script '" . $judgeTask['run_script_id'] . "'");
                    $description = 'combined run/compare script ' . $judgeTask['run_script_id'] . ' crashed with exit code ' . $compareExitCode . ", expected one of 42/43";
                    $this->disable('run_script', 'run_script_id', $judgeTask['run_script_id'], $description, $judgeTask['judgetaskid']);
                } else {
                    logmsg(LOG_ERR, "comparing failed for compare script '" . $judgeTask['compare_script_id'] . "'");
                    logmsg(LOG_ERR, "compare script meta data:\n" . dj_file_get_contents($passdir . '/compare.meta'));
                    $description = 'compare script ' . $judgeTask['compare_script_id'] . ' crashed with exit code ' . $compareExitCode . ", expected one of 42/43";
                    $this->disable('compare_script', 'compare_script_id', $judgeTask['compare_script_id'], $description, $judgeTask['judgetaskid']);
                }
                return false;
            }

            $new_judging_run = [
                'runresult' => urlencode($result),
                'start_time' => urlencode((string)$startTime),
                'end_time' => urlencode((string)microtime(true)),
                'runtime' => urlencode((string)$runtime),
                'output_run' => $this->restEncodeFile($passdir . '/program.out', $output_storage_limit),
                'output_error' => $this->restEncodeFile($passdir . '/program.err', $output_storage_limit),
                'output_system' => $this->restEncodeFile($passdir . '/system.out', $output_storage_limit),
                'metadata' => $this->restEncodeFile($passdir . '/program.meta', false),
                'output_diff' => $this->restEncodeFile($passdir . '/feedback/judgemessage.txt', $output_storage_limit),
                'hostname' => $this->myhost,
                'testcasedir' => $testcasedir,
                'compare_metadata' => $this->restEncodeFile($passdir . '/compare.meta', false),
            ];

            if ($passLimit > 1) {
                $passes[] = $this->buildPassData(
                    $passCnt,
                    $passStartTime,
                    $new_judging_run,
                    $passCnt > 1 ? $this->restEncodeFile($input, $output_storage_limit) : null
                );
            }

            if (file_exists($passdir . '/feedback/teammessage.txt')) {
                $new_judging_run['team_message'] = $this->restEncodeFile($passdir . '/feedback/teammessage.txt', $output_storage_limit);
            }

            $score = "";
            if (file_exists($passdir . '/feedback/score.txt')) {
                $scoreValue = trim(dj_file_get_contents($passdir . '/feedback/score.txt'));
                if ($scoreValue === '') {
                    $scoreValue = '0';
                }
                if (!is_numeric($scoreValue)) {
                    $description = sprintf(
                        "compare script %s produced invalid (non-numeric) score: '%s'",
                        $judgeTask['compare_script_id'],
                        substr($scoreValue, 0, 100)
                    );
                    logmsg(LOG_ERR, $description);
                    $this->disable('compare_script', 'compare_script_id', $judgeTask['compare_script_id'], $description, $judgeTask['judgetaskid']);
                    return false;
                }
                // Normalize scientific notation (e.g. "1e-3") to fixed-point
                // decimal, since bccomp does not accept scientific notation.
                // See: https://github.com/php/php-src/issues/17876
                if (preg_match('/^([+-]?\d+\.?\d*)[eE]([+-]?\d+)$/', $scoreValue, $m)) {
                    $exp = (int)$m[2];
                    if ($exp >= 0) {
                        $scoreValue = bcmul($m[1], bcpow('10', (string)$exp), 9);
                    } else {
                        $scoreValue = bcdiv($m[1], bcpow('10', (string)abs($exp)), 9);
                    }
                }
                if (bccomp($scoreValue, '0', 9) < 0) {
                    $description = sprintf(
                        "compare script %s produced negative score: '%s'",
                        $judgeTask['compare_script_id'],
                        $scoreValue
                    );
                    logmsg(LOG_ERR, $description);
                    $this->disable('compare_script', 'compare_script_id', $judgeTask['compare_script_id'], $description, $judgeTask['judgetaskid']);
                    return false;
                }
                $new_judging_run['score'] = base64_encode($scoreValue);
                $score = ", score: " . $scoreValue;
            }

            if ($passLimit > 1) {
                logmsg(LOG_INFO, ' ' . ($result === 'correct' ? "   \033[0;32m✔\033[0m" : "   \033[1;31m✗\033[0m")
                    . '  ...done in ' . $metadata['wall-time'] . 's (CPU: ' . $runtime . 's), result: ' . $result);
            }

            $hasNextPass = file_exists($passdir . '/feedback/nextpass.in');

            // The spec states we have to treat it is a judge error if
            // `nextpass.in` is produced when exiting with any other code
            // than 42.
            if ($hasNextPass) {
                $compareMeta = $this->readMetadata($passdir . '/compare.meta');
                /** @var MetaData_Compare $compareMeta */
                if ((int)$compareMeta['exitcode'] !== self::COMPARE_EXITCODE_CORRECT) {
                    $description = sprintf(
                        "compare script %s created 'nextpass.in' but exited with code %s, expected %d",
                        $judgeTask['compare_script_id'],
                        $compareMeta['exitcode'],
                        self::COMPARE_EXITCODE_CORRECT
                    );
                    logmsg(LOG_ERR, $description);
                    $this->disable('compare_script', 'compare_script_id', $judgeTask['compare_script_id'], $description, $judgeTask['judgetaskid']);
                    return false;
                }
            }

            if ($result !== 'correct') {
                break;
            }
            if ($hasNextPass) {
                $input = $passdir . '/feedback/nextpass.in';
                $nextPass = true;
            } else {
                break;
            }
        }
        if ($nextPass) {
            $description = "validator produced more passes than allowed ($passLimit)";
            $this->disable('compare_script', 'compare_script_id', $judgeTask['compare_script_id'], $description, $judgeTask['judgetaskid']);
            return false;
        }

        if ($passLimit > 1) {
            $new_judging_run = $this->finalizeMultipassRun($new_judging_run, $passes);
        }

        $ret = true;
        if ($result === 'correct') {
            // Correct results get reported asynchronously, so we can continue judging in parallel.
            $this->reportJudgingRun($judgeTask, $new_judging_run, asynchronous: true);
        } else {
            // This run was incorrect, only continue with the remaining judge tasks
            // if we are told to do so.
            $needsMoreWork = $this->reportJudgingRun($judgeTask, $new_judging_run, asynchronous: false);
            $ret = (bool)$needsMoreWork;
        }

        if ($passLimit == 1) {
            $walltime = $metadata['wall-time'] ?? '?';
            logmsg(LOG_INFO, ' ' . ($result === 'correct' ? " \033[0;32m✔\033[0m" : " \033[1;31m✗\033[0m")
                . '  ...done in ' . $walltime . 's (CPU: ' . $runtime . 's), result: ' . $result . $score);
        }

        // done!
        return $ret;
    }

    /**
     * @param JudgingRun $judgingRun
     * @return array<string, int|string>
     */
    private function buildPassData(
        int $passCnt,
        float $passStartTime,
        array $judgingRun,
        ?string $encodedInput = null
    ): array {
        $passData = [
            'pass' => $passCnt,
            'start_time' => urlencode((string)$passStartTime),
        ] + array_intersect_key($judgingRun, array_flip([
            'runresult', 'end_time', 'runtime', 'output_run',
            'output_error', 'output_system', 'metadata', 'output_diff', 'compare_metadata',
        ]));
        // Every pass but the first runs on the input the validator generated.
        if ($passCnt > 1 && $encodedInput !== null) {
            $passData['input'] = $encodedInput;
        }
        return $passData;
    }

    /**
     * @param JudgingRun $judgingRun
     * @param list<array<string, int|string>> $passes
     * @return JudgingRun
     */
    private function finalizeMultipassRun(array $judgingRun, array $passes): array
    {
        $maxRuntime = null;
        foreach ($passes as $pass) {
            $passRuntime = (string)$pass['runtime'];
            if ($passRuntime !== '' && ($maxRuntime === null || (float)$passRuntime > (float)$maxRuntime)) {
                $maxRuntime = $passRuntime;
            }
        }
        if ($passes !== []) {
            $judgingRun['pass'] = (string)$passes[array_key_last($passes)]['pass'];
        }
        $judgingRun['runtime'] = $maxRuntime ?? '';
        $judgingRun['passes'] = json_encode($passes, JSON_THROW_ON_ERROR);
        return $judgingRun;
    }

    /**
     * @param JudgeTask $judgeTask
     * @param JudgingRun $new_judging_run
     */
    private function reportJudgingRun(array $judgeTask, array $new_judging_run, bool $asynchronous): ?string
    {
        $judgeTaskId = $judgeTask['judgetaskid'];

        if ($asynchronous && function_exists('pcntl_fork')) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                logmsg(LOG_WARNING, "Could not fork to report result for jt$judgeTaskId asynchronously, reporting synchronously.");
                // Fallback to synchronous reporting by continuing in this process.
            } elseif ($pid > 0) {
                // Parent process, nothing more to do here.
                logmsg(LOG_DEBUG, "Forked a child with PID $pid to report judging run for jt$judgeTaskId.");
                return null;
            } else {
                // Child process: reset signal handlers to default.
                pcntl_signal(SIGTERM, SIG_DFL);
                pcntl_signal(SIGINT, SIG_DFL);
                pcntl_signal(SIGHUP, SIG_DFL);
                pcntl_signal(SIGUSR1, SIG_DFL);

                // The child should use its own curl handle to avoid issues with sharing handles
                // between processes.
                $endpoint = $this->endpoint;
                $this->endpoint['ch'] = $this->setupCurlHandle($endpoint['user'], $endpoint['pass']);
            }
        } elseif ($asynchronous) {
            logmsg(LOG_WARNING, "pcntl extension not available, reporting result for jt$judgeTaskId synchronously.");
        }

        $isChild = isset($pid) && $pid === 0;

        $success = false;
        for ($i = 0; $i < 5; $i++) {
            if ($i > 0) {
                $sleep_ms = 100 + random_int(200, ($i + 1) * 1000);
                dj_sleep(0.001 * $sleep_ms);
            }
            $response = $this->request(
                sprintf(
                    'judgehosts/add-judging-run/%s/%s',
                    $new_judging_run['hostname'],
                    urlencode((string)$judgeTaskId)
                ),
                'POST',
                $new_judging_run,
                false
            );
            if ($response !== null) {
                logmsg(LOG_DEBUG, "Adding judging run result for jt$judgeTaskId successful.");
                $success = true;
                break;
            }
            logmsg(LOG_WARNING, "Failed to report jt$judgeTaskId in attempt #" . ($i + 1) . ".");
        }

        if (!$success) {
            $message = "Final attempt of uploading jt$judgeTaskId was unsuccessful, giving up.";
            if ($isChild) {
                error($message);
            } else {
                warning($message);
                return null;
            }
        }

        if ($isChild) {
            exit(0);
        }

        return $response;
    }

    /**
     * @return array{input: string, output: string}|null
     */
    private function fetchTestcase(string $workdirpath, string $testcase_id, int $judgetaskid, string $testcase_hash): ?array
    {
        // Get both in- and output files, only if we didn't have them already.
        $tcfile = [];
        $bothFilesExist = true;
        foreach (['input', 'output'] as $inout) {
            $testcasedir = $workdirpath . '/testcase/' . $testcase_id;
            if (!is_dir($testcasedir)) {
                mkdir($testcasedir, 0755, true);
            }
            $tcfile[$inout] = $testcasedir . '/'
                . $testcase_hash . '.' .
                ($inout == 'input' ? 'in' : 'out');
            if (!file_exists($tcfile[$inout])) {
                $bothFilesExist = false;
            }
        }
        if ($bothFilesExist) {
            // Check a cached testcase only the first time this process uses it.
            if (isset($this->verifiedTestcases[$tcfile['input']])) {
                return $tcfile;
            }
            if ($this->testcaseMatchesHash($tcfile, $testcase_hash)) {
                $this->verifiedTestcases[$tcfile['input']] = true;
                return $tcfile;
            }
            logmsg(LOG_WARNING, "Cached testcase $testcase_id does not match hash $testcase_hash, fetching it again.");
        }
        $content = $this->request(sprintf('judgehosts/get_files/testcase/%s', $testcase_id), 'GET', '', false);
        if ($content === null) {
            $error = 'Download of testcase failed for case ' . $testcase_id . ', check your problem integrity.';
            logmsg(LOG_ERR, $error);
            $this->disable('testcase', 'testcaseid', $testcase_id, $error, $judgetaskid);
            return null;
        }
        $files = dj_json_decode($content);
        unset($content);
        // Only move the files into the cache once they match the hash.
        $tmpfile = [
            'input' => $tcfile['input'] . '.tmp',
            'output' => $tcfile['output'] . '.tmp',
        ];
        foreach ($files as $file) {
            $filename = $tmpfile[$file['filename']];
            file_put_contents($filename, base64_decode($file['content']));
        }
        unset($files);

        if (!$this->testcaseMatchesHash($tmpfile, $testcase_hash)) {
            foreach ($tmpfile as $filename) {
                if (file_exists($filename)) {
                    unlink($filename);
                }
            }
            $error = 'Downloaded testcase ' . $testcase_id . ' does not match hash ' . $testcase_hash
                . ', check your problem integrity.';
            logmsg(LOG_ERR, $error);
            $this->disable('testcase', 'testcaseid', $testcase_id, $error, $judgetaskid);
            return null;
        }
        foreach (['input', 'output'] as $inout) {
            if (!rename($tmpfile[$inout], $tcfile[$inout])) {
                $this->disable('judgehost', 'hostname', $this->myhost, "Could not move testcase file to '$tcfile[$inout]'.", $judgetaskid);
                return null;
            }
        }
        $this->verifiedTestcases[$tcfile['input']] = true;

        logmsg(LOG_INFO, "  💾 Fetched new testcase $testcase_id.");
        return $tcfile;
    }

    /**
     * @param array{input: string, output: string} $tcfile
     */
    private function testcaseMatchesHash(array $tcfile, string $testcase_hash): bool
    {
        return md5_file($tcfile['input']) . '_' . md5_file($tcfile['output']) === $testcase_hash;
    }

    private function initsignals(): void
    {
        pcntl_signal(SIGTERM, self::signalHandler(...));
        pcntl_signal(SIGINT, self::signalHandler(...));
        pcntl_signal(SIGHUP, self::signalHandler(...));
        pcntl_signal(SIGUSR1, self::signalHandler(...));
    }
}

// Only run the daemon if not in test mode
if (!defined('DOMJUDGE_TESTING')) {
    $daemon = new JudgeDaemon();
    $daemon->run();
}
