<?php declare(strict_types=1);
/**
 * Miscellaneous helper functions
 *
 * Part of the DOMjudge Programming Contest Jury System and licensed
 * under the GNU GPL. See README and COPYING for details.
 */

require_once('lib.wrappers.php');

/**
 * Calculate timelimit overshoot from actual timelimit and configured
 * overshoot that can be specified as a sum,max,min of absolute and
 * relative times. Returns overshoot seconds as a float.
 */
function overshoot_time(float $timelimit, string $overshoot_cfg) : float
{
    $tokens = preg_split('/([+&|])/', $overshoot_cfg, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($tokens === false) {
        error("failed parsing/splitting overshoot string '$overshoot_cfg'");
    }
    if (count($tokens) !== 1 && count($tokens) !== 3) {
        error("expected 1 or 3 tokens got: '" . count($tokens) . "' from timelimit overshoot string '$overshoot_cfg'");
    }

    $val1 = overshoot_parse($timelimit, $tokens[0]);
    if (count($tokens) === 1) {
        return $val1;
    }

    $val2 = overshoot_parse($timelimit, $tokens[2]);
    switch ($tokens[1]) {
        case '+':
            return $val1 + $val2;
        case '|':
            return max($val1, $val2);
        case '&':
            return min($val1, $val2);
    }
    error("invalid timelimit overshoot string '$overshoot_cfg'");
}

/**
 * Helper function for overshoot_time(), returns overshoot for single token.
 */
function overshoot_parse(float $timelimit, string $token) : float
{
    $ret = sscanf($token, '%d%c%n', $val, $type, $len);
    if ($ret === null || $ret !== 3 || strlen($token) !== $len) {
        error("invalid timelimit overshoot token '$token'");
    }

    if ($val < 0) {
        error("timelimit overshoot cannot be negative: '$token'");
    }
    switch ($type) {
        case 's':
            return $val;
        case '%':
            return $timelimit * 0.01*$val;
        default:
            error("invalid timelimit overshoot token '$token'");
    }
}

/**
 * Call alert plugin program to perform user configurable action on
 * important system events. See default alert script for more details.
 */
function alert(string $msgtype, string $description = ''): void
{
    system(LIBDIR . "/alert '$msgtype' '$description' &");
}

/**
 * Append content to a file.
 *
 * @param string $filename The file to append to
 * @param string $content  The content to append
 * @return int|false       The number of bytes that were written to the file, or false on failure.
 */
function appendToFile(string $filename, string $content): int|false
{
    return file_put_contents($filename, $content, FILE_APPEND);
}
