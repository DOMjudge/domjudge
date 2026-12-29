<?php declare(strict_types=1);

namespace App\Tests\Unit\Utils;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Entity\TeamAffiliation;
use App\Utils\Utils;
use Generator;
use PHPUnit\Framework\TestCase;

class UtilsTest extends TestCase
{
    /**
     * Test that the absTime function returns the correct data
     */
    public function testAbsTime(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('Asia/Kathmandu');
        self::assertEquals('2009-02-14T05:16:30.000+05:45', Utils::absTime(1234567890));
        date_default_timezone_set($tz);
    }

    /**
     * Test that the absTime function returns the correct data when using a
     * time with millisecond precision
     */
    public function testAbsTimeWithMillis(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('Asia/Kathmandu');
        self::assertEquals('2009-02-14T05:16:30.987+05:45', Utils::absTime(1234567890.98765));
        date_default_timezone_set($tz);
    }

    /**
     * Test that the absTime function returns the correct data when using a
     * time with millisecond precision when flooring the result
     */
    public function testAbsTimeWithMillisFloored(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('Asia/Kathmandu');
        self::assertEquals('2009-02-14T05:16:30+05:45', Utils::absTime(1234567890.98765, true));
        date_default_timezone_set($tz);
    }

    /**
     * Test that the absTime function returns the correct data when using a
     * time with 0000 milliseconds
     */
    public function testAbsTimeWithMillis9999(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('Asia/Kathmandu');
        self::assertEquals('1970-01-01T06:48:31.999+05:30', Utils::absTime(4711.9999));
        date_default_timezone_set($tz);
    }

    /**
     * Test that the absTime function returns null on null epoch
     */
    public function testAbsTimeNull(): void
    {
        self::assertNull(Utils::absTime(null));
    }

    /**
     * Test that the relTime function returns the correct data
     */
    public function testRelTime(): void
    {
        self::assertEquals('1:18:31.000', Utils::relTime(4711));
    }

    /**
     * Test that the relTime function returns the plus sign
     */
    public function testRelTimeWithPlus(): void
    {
        self::assertEquals('+1:18:31.000', Utils::relTime(4711, includePlus: true));
    }

    /**
     * Test that the relTime function returns the correct data when using a
     * time with millisecond precision
     */
    public function testRelTimeWithMillis(): void
    {
        self::assertEquals('1:18:31.081', Utils::relTime(4711.0815));
    }

    /**
     * Test that the relTime function returns the correct data when using a
     * time with millisecond precision when flooring the result
     */
    public function testRelTimeWithMillisFloored(): void
    {
        self::assertEquals('1:18:31', Utils::relTime(4711.0815, true));
    }

    /**
     * Test that the relTIme function returns the correct data when using a
     * time with 0000 milliseconds
     */
    public function testRelTimeWithMillis9999(): void
    {
        self::assertEquals('1:18:31.999', Utils::relTime(4711.9999));
    }

    /**
     * Test that the relTime function returns the correct data when using a
     * negative value
     */
    public function testNegativeRelTime(): void
    {
        self::assertEquals('-3:25:45.000', Utils::relTime(-12345));
    }

    /**
     * Test that the relTime function returns the correct data when using a
     * negative value and a time with millisecond precision
     */
    public function testNegativeRelTimeWithMillis(): void
    {
        self::assertEquals('-3:25:45.678', Utils::relTime(-12345.6789));
    }

    /**
     * Test that the relTime function returns the correct data when using a
     * negative value and a time with millisecond precision when flooring the result
     */
    public function testNegativeRelTimeWithMillisFloored(): void
    {
        self::assertEquals('-3:25:45', Utils::relTime(-12345.6789, true));
    }

    /**
     * Test the relTimeToSeconds function with basic data.
     */
    public function testRelTimeToSeconds(): void
    {
        self::assertEquals(1*3600 + 2*60 + 3, Utils::relTimeToSeconds('1:02:03'));
    }

    /**
     * Test the relTimeToSeconds function with millisecond precision.
     */
    public function testRelTimeToSecondsWithMillis(): void
    {
        self::assertEquals(10.123, Utils::relTimeToSeconds('0:00:10.123'));
    }

    public function testMinutesOrRelTimeToMinutes(): void
    {
        self::assertSame(20, Utils::minutesOrRelTimeToMinutes(20));
        self::assertSame(20, Utils::minutesOrRelTimeToMinutes('20'));
        self::assertSame(20, Utils::minutesOrRelTimeToMinutes('0:20:00'));
        self::assertSame(20, Utils::minutesOrRelTimeToMinutes('0:20:59.999'));
        self::assertSame(80, Utils::minutesOrRelTimeToMinutes('1:20:00'));
    }

    /**
     * Test the relTimeToSeconds function with negative reltime.
     */
    public function testRelTimeToSecondsWithNegative(): void
    {
        self::assertEquals(-(1*3600 + 2*60 + 3), Utils::relTimeToSeconds('-1:02:03'));
    }

    /**
     * Test that the toEpochFloat function works with a leap day
     */
    public function testToEpochFloatLeapday(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('Europe/Amsterdam');
        self::assertEquals(1583017140.000123, Utils::toEpochFloat('2020-02-29T23:59:00.000123+01:00'));
        date_default_timezone_set($tz);
    }

    /**
     * Test that the toEpochFloat function works on a DST change
     */
    public function testToEpochFloatDstChange(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('Europe/Amsterdam');
        self::assertEquals(1572140520.010203, Utils::toEpochFloat('2019-10-27T02:42:00.010203+01:00'));
        self::assertEquals(1572136920.010203, Utils::toEpochFloat('2019-10-27T02:42:00.010203+02:00'));
        date_default_timezone_set($tz);
    }

    /**
     * Test that the toEpochFloat works with random data
     */
    public function testAbsTimeToEpochFloatRandom(): void
    {
        $tz_orig = date_default_timezone_get();

        $timezones = [
            'Asia/Kathmandu',
            'Europe/Amsterdam',
            'Europe/London',
            'America/St_Johns',
            'Pacific/Auckland',
            'UTC'
        ];
        foreach ($timezones as $tz) {
            date_default_timezone_set($tz);

            $now = time();
            $year = 365*24*3600;
            for ($i=0; $i<10000; $i++) {
                $t = (float)sprintf('%d.%03d', $now - $year + random_int(0, 2*$year), random_int(0, 999));
                $t2 = Utils::toEpochFloat(Utils::absTime($t));
                self::assertEqualsWithDelta($t, $t2, 0.0000001, "comparing random times in TZ=$tz");
            }
        }

        date_default_timezone_set($tz_orig);
    }

    /**
     * Test that printtime returns an empty string when no date is passed
     */
    public function testPrinttimeNotime(): void
    {
        self::assertEquals('', Utils::printTime(null, "H:i"));
    }

    /**
     * Test that the printtime function returns the correct result
     */
    public function testPrinttime(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $timestamp = 1544964581.3604;
        $expected = '2018-12-16 12:49';
        self::assertEquals($expected, Utils::printtime($timestamp, 'Y-m-d H:i'));
        date_default_timezone_set($tz);
    }

    /**
     * Test that the printtimediff function returns the correct result
     */
    public function testPrinttimediff(): void
    {
        // Test the empty end case,
        self::assertEquals("00:00", Utils::printtimediff(microtime(true)));

        $start = $end = 1544964581.3604;

        self::assertEquals("00:00", Utils::printtimediff($start, $end));

        $end += 2;
        self::assertEquals("00:02", Utils::printtimediff($start, $end));

        $end += 123;
        self::assertEquals("02:05", Utils::printtimediff($start, $end));

        $end += 4*60;
        self::assertEquals("06:05", Utils::printtimediff($start, $end));

        $end += 59;
        self::assertEquals("07:04", Utils::printtimediff($start, $end));

        $end += 13*60;
        self::assertEquals("20:04", Utils::printtimediff($start, $end));

        $end += (3*Utils::DAY_IN_SECONDS);
        self::assertEquals("3d 0:20:04", Utils::printtimediff($start, $end));

        $end += (365*Utils::DAY_IN_SECONDS);
        self::assertEquals("368d 0:20:04", Utils::printtimediff($start, $end));
    }

    /**
     * Test the difftime function
     */
    public function testDifftime(): void
    {
        $now = Utils::now();
        $offset = 10;
        $soon = $now + $offset;

        self::assertEquals(0, Utils::difftime($now, $now));
        self::assertEquals($offset, Utils::difftime($soon, $now));
        self::assertEquals(-$offset, Utils::difftime($now, $soon));
    }

    /**
     * Test the results of calculating the difference between two times.
     * Note: the function "assumes" the first is larger than the second
     * according to its specification.
     */
    public function testTimeStringDiff(): void
    {
        self::assertEquals("01:00:00", Utils::timeStringDiff("16:00:00", "15:00:00"));
        self::assertEquals("00:00:03", Utils::timeStringDiff("16:00:00", "15:59:57"));
        self::assertEquals("00:00:00", Utils::timeStringDiff("16:43:12", "16:43:12"));
        self::assertEquals("00:14:55", Utils::timeStringDiff("01:50:50", "01:35:55"));
        self::assertEquals("01:14:55", Utils::timeStringDiff("01:50:50", "00:35:55"));
        self::assertEquals("01:14:55", Utils::timeStringDiff("01:50:50", "35:55"));
    }

    /**
     * Test function that converts colour name to hex notation.
     * If value is already hexadecimal, return it unchanged.
     */
    public function testConvertToHexNoop(): void
    {
        $color = '#aa43c3';
        self::assertEquals($color, Utils::convertToHex($color));
        $color = '#CCA';
        self::assertEquals($color, Utils::convertToHex($color));
    }

    /**
     * Test function that converts colour name to hex notation.
     * Returns correct value for known colour names.
     */
    public function testConvertToHexConvert(): void
    {
        self::assertEquals('#B22222', Utils::convertToHex('firebrick'));
        self::assertEquals('#00BFFF', Utils::convertToHex('deep sky blue'));
        self::assertEquals('#FFD700', Utils::convertToHex('GOLD'));
        self::assertEquals('#B8860B', Utils::convertToHex('darkgoldenrod '));
        self::assertEquals('#aabbcc', Utils::convertToHex('#aabbcc'));
        self::assertEquals('#aaabbbccc', Utils::convertToHex('#aaabbbccc'));
        self::assertEquals('#def', Utils::convertToHex('#def'));
        self::assertEquals('#f1A', Utils::convertToHex('#f1A'));
    }

    public function testParseHexColor(): void
    {
        self::assertEquals([255, 255, 255], Utils::parseHexColor('#ffffff'));
        self::assertEquals([0, 0, 0], Utils::parseHexColor('#000000'));
        self::assertEquals([0, 0, 0], Utils::parseHexColor('#000'));
        self::assertEquals([171, 205, 239], Utils::parseHexColor('#abcdef'));
        self::assertEquals([254, 220, 186], Utils::parseHexColor('#FEDCBA'));
    }

    public function testComponentToHex(): void
    {
        self::assertEquals('00', Utils::componentToHex(0));
        self::assertEquals('ff', Utils::componentToHex(255));
        self::assertEquals('ab', Utils::componentToHex(171));
        self::assertEquals('fe', Utils::componentToHex(254));
    }

    public function testRgbToHex(): void
    {
        self::assertEquals('#ffffff', Utils::rgbToHex([255, 255, 255]));
        self::assertEquals('#000000', Utils::rgbToHex([0, 0, 0]));
        self::assertEquals('#abcdef', Utils::rgbToHex([171, 205, 239]));
        self::assertEquals('#fedcba', Utils::rgbToHex([254, 220, 186]));
    }

    public function testRelativeLuminance(): void
    {
        self::assertEquals(0.0, Utils::relativeLuminance("#000000"));
        self::assertEquals(1.0, Utils::relativeLuminance("#FFFfff"));
        self::assertEquals(0.00751604342389449, Utils::relativeLuminance("#123"));
    }

    /**
     * Test that the APCA contrast function returns the correct data
     */
    public function testApcaContrast(): void
    {
        self::assertEquals(-114.0, Utils::apcaContrast("#fff", "#000000"));
        self::assertEquals(-114.0, Utils::apcaContrast("#ffffff", "#000000"));
        self::assertEquals(-114.0, Utils::apcaContrast("#fffffffff", "#000"));
        self::assertEquals(114.0, Utils::apcaContrast("#000000", "#ffffff"));
        self::assertEquals(0.0, Utils::apcaContrast("#fffFFF", "#FFFfff"));
        self::assertEquals(-0.36, Utils::apcaContrast("#111", "#111"));
    }

    public function testHexToForegroundAndBorder(): void
    {
        self::assertEquals(["#000000", "#bfbd9d"], Utils::hexToForegroundAndBorder("#fffDDD"));
        self::assertEquals(["#ffffff", "#000000"], Utils::hexToForegroundAndBorder("#000000"));
        self::assertEquals(["#000000", "#6a7b8c"], Utils::hexToForegroundAndBorder("#ABC"));
        self::assertEquals(["#000000", "#6a7b8c"], Utils::hexToForegroundAndBorder("#AAABBBCCC"));
    }

    /**
     * Test function that converts colour name to hex notation.
     * Returns null for unknown values.
     */
    public function testConvertToHexUnknown(): void
    {
        self::assertNull(Utils::convertToHex('doesnotexist'));
        self::assertNull(Utils::convertToHex('#aabbccdd'));
        self::assertNull(Utils::convertToHex('#12345h'));
        self::assertNull(Utils::convertToHex('#1234'));
        self::assertNull(Utils::convertToHex('#12'));
    }

    /**
     * Test function that converts colour hex notation to (nearest) name.
     * If value is not hexadecimal, return it unchanged.
     */
    public function testConvertToColorNoop(): void
    {
        $color = 'doesnotexist';
        self::assertEquals($color, Utils::convertToColor($color));
        $color = 'darkgoldenrod';
        self::assertEquals($color, Utils::convertToColor($color));
        $color = '#aabbccdd';
        self::assertEquals($color, Utils::convertToColor($color));
        $color = '#12346h';
        self::assertEquals($color, Utils::convertToColor($color));
        $color = '#1234';
        self::assertEquals(null, Utils::convertToColor($color));
    }

    /**
     * Test function that converts colour hex notation to (nearest) name.
     * Returns correct value for known colour names.
     */
    public function testConvertToColorConvertExact(): void
    {
        self::assertEquals('firebrick', Utils::convertToColor('#B22222'));
        self::assertEquals('firebrick', Utils::convertToColor('#b22222'));
        self::assertEquals('red', Utils::convertToColor('#F00'));
        self::assertEquals('lightsteelblue', Utils::convertToColor('#ACD'));
    }

    /**
     * Test function that converts colour hex notation to (nearest) name.
     * Returns correct closest value for known colour names.
     */
    public function testConvertToColorConvertClosest(): void
    {
        self::assertEquals('white', Utils::convertToColor('#fffffe'));
        self::assertEquals('black', Utils::convertToColor('#000010'));
    }

    /**
     * Test float rounding function called with null.
     */
    public function testRoundedFloatNull(): void
    {
        self::assertNull(Utils::roundedFloat(null));
    }

    /**
     * Test float rounding function called with a number without decimals.
     */
    public function testRoundedFloatNoDecimals(): void
    {
        self::assertEquals(-5, Utils::roundedFloat(-5));
        self::assertEquals(100, Utils::roundedFloat(100));
    }

    /**
     * Test float rounding function called with a number with decimals to default number of decimals.
     */
    public function testRoundedFloatDecimals(): void
    {
        self::assertEquals(6.01, Utils::roundedFloat(6.01));
        self::assertEquals(6.002, Utils::roundedFloat(6.002));
        self::assertEquals(6.002, Utils::roundedFloat(6.00213));
        self::assertEquals(6.002, Utils::roundedFloat(6.0025123));
    }

    /**
     * Test float rounding function called with a number with decimals to a specified number of decimals.
     */
    public function testRoundedFloatDecimalsSpecifiedLength(): void
    {
        self::assertEquals(6.01, Utils::roundedFloat(6.01, 2));
        self::assertEquals(6.01, Utils::roundedFloat(6.01, 5));
        self::assertEquals(6.0024, Utils::roundedFloat(6.0024, 4));
        self::assertEquals(6, Utils::roundedFloat(6.00213, 0));
        self::assertEquals(6.02, Utils::roundedFloat(6.025123, 2));
    }

    /**
     * Test that penalty time is correctly calculated.
     */
    public function testCalcPenaltyTime(): void
    {
        self::assertEquals(0, Utils::calcPenaltyTime(true, 1, 20, false));
        self::assertEquals(20, Utils::calcPenaltyTime(true, 2, 20, false));
        self::assertEquals(40, Utils::calcPenaltyTime(true, 3, 20, false));
        self::assertEquals(60, Utils::calcPenaltyTime(true, 4, 20, false));
        self::assertEquals(0, Utils::calcPenaltyTime(true, 1, 25, false));
        self::assertEquals(25, Utils::calcPenaltyTime(true, 2, 25, false));
        self::assertEquals(50, Utils::calcPenaltyTime(true, 3, 25, false));
        self::assertEquals(75, Utils::calcPenaltyTime(true, 4, 25, false));
    }

    /**
     * Test that penalty time is correctly calculated in seconds.
     */
    public function testCalcPenaltyTimeSeconds(): void
    {
        self::assertEquals(0, Utils::calcPenaltyTime(true, 1, 20, true));
        self::assertEquals(1200, Utils::calcPenaltyTime(true, 2, 20, true));
        self::assertEquals(2400, Utils::calcPenaltyTime(true, 3, 20, true));
        self::assertEquals(3600, Utils::calcPenaltyTime(true, 4, 20, true));
        self::assertEquals(0, Utils::calcPenaltyTime(true, 1, 50, true));
        self::assertEquals(3000, Utils::calcPenaltyTime(true, 2, 50, true));
        self::assertEquals(6000, Utils::calcPenaltyTime(true, 3, 50, true));
        self::assertEquals(9000, Utils::calcPenaltyTime(true, 4, 50, true));
    }

    /**
     * Test that penalty time is correctly calculated: problem not solved.
     */
    public function testCalcPenaltyTimeNotSolved(): void
    {
        self::assertEquals(0, Utils::calcPenaltyTime(false, 1, 20, false));
        self::assertEquals(0, Utils::calcPenaltyTime(false, 2, 20, false));
        self::assertEquals(0, Utils::calcPenaltyTime(false, 3, 20, false));
        self::assertEquals(0, Utils::calcPenaltyTime(false, 4, 20, false));
        self::assertEquals(0, Utils::calcPenaltyTime(false, 1, 25, false));
        self::assertEquals(0, Utils::calcPenaltyTime(false, 2, 25, false));
        self::assertEquals(0, Utils::calcPenaltyTime(false, 3, 25, true));
        self::assertEquals(0, Utils::calcPenaltyTime(false, 4, 25, true));
    }

    /**
     * Test that the scoreboard time is correctly truncated, time is in seconds
     */
    public function testScoreTimeInSeconds(): void
    {
        self::assertEquals(0, Utils::scoretime(0, true));
        self::assertEquals(0, Utils::scoretime(0.05, true));
        self::assertEquals(10, Utils::scoretime(10.9, true));
    }

    /**
     * Test that the scoreboard time is correctly truncated, time is in minutes
     */
    public function testScoreTimeInMinutes(): void
    {
        self::assertEquals(0, Utils::scoretime(0, false));
        self::assertEquals(0, Utils::scoretime(35, false));
        self::assertEquals(0, Utils::scoretime(59.9, false));
        self::assertEquals(1, Utils::scoretime(60, false));
        self::assertEquals(1, Utils::scoretime(60.2, false));
        self::assertEquals(5, Utils::scoretime(332, false));
    }

    /**
     * Test that printhost truncates a hostname
     */
    public function testPrinthost(): void
    {
        self::assertEquals("my", Utils::printhost("my.example.hostname.example.com"));
        self::assertEquals("hostonly", Utils::printhost("hostonly"));
    }

    /**
     * Test that printhost does not truncate a hostname
     */
    public function testPrinthostFull(): void
    {
        self::assertEquals("my.example.hostname.example.com", Utils::printhost("my.example.hostname.example.com", true));
        self::assertEquals("hostonly", Utils::printhost("hostonly", true));
    }

    /**
     * Test that printhost does not truncate an IP address.
     */
    public function testPrinthostIP(): void
    {
        self::assertEquals("127.0.0.1", Utils::printhost("127.0.0.1"));
        self::assertEquals("2001:610:0:800f:f816:3eff:fe15:c440", Utils::printhost("2001:610:0:800f:f816:3eff:fe15:c440"));
        self::assertEquals("127.0.0.1", Utils::printhost("127.0.0.1", true));
    }

    /**
     * Test that printsize prints some sizes
     */
    public function testPrintsize(): void
    {
        self::assertEquals("0 B", Utils::printsize(0));
        self::assertEquals("1000 B", Utils::printsize(1000));
        self::assertEquals("1023 B", Utils::printsize(1023));
        self::assertEquals("1 KB", Utils::printsize(1024));
        self::assertEquals("1.0 KB", Utils::printsize(1025));
        self::assertEquals("1.0 KB", Utils::printsize(1075));
        self::assertEquals("1.1 KB", Utils::printsize(1076));
        self::assertEquals("2 KB", Utils::printsize(2048));
        self::assertEquals("2.5 KB", Utils::printsize(2560));
        self::assertEquals("5 MB", Utils::printsize(5242880));
        self::assertEquals("23 GB", Utils::printsize(24696061952));
    }

    /**
     * Test that printsize prints some sizes with specified number of decimals
     */
    public function testPrintsizeDecimalsSpecified(): void
    {
        self::assertEquals("0 B", Utils::printsize(0, 4));
        self::assertEquals("1.00 KB", Utils::printsize(1025, 2));
        self::assertEquals("3 KB", Utils::printsize(2560, 0));
        self::assertEquals("5 MB", Utils::printsize(5242880, 10));
        self::assertEquals("22.999999254941940 GB", Utils::printsize(24696061152, 15));
    }

    /**
     * Basic testing of the LCSdiff function
     */
    public function testComputeLcsDiff(): void
    {
        $line_a = "DOMjudge is a system for running programming contests,";
        $line_b = "DOMjudge is a very good system for running programming contests,";
        $line_c = "DOMjudge is for running some programming contests,";

        $diff = Utils::computeLcsDiff($line_a, $line_b);
        self::assertTrue($diff[0]);
        self::assertFalse($diff[2]);
        self::assertSame([
            ['type' => 'same', 'text' => 'DOMjudge'],
            ['type' => 'same', 'text' => 'is'],
            ['type' => 'same', 'text' => 'a'],
            ['type' => 'ins', 'text' => 'very'],
            ['type' => 'ins', 'text' => 'good'],
            ['type' => 'same', 'text' => 'system'],
            ['type' => 'same', 'text' => 'for'],
            ['type' => 'same', 'text' => 'running'],
            ['type' => 'same', 'text' => 'programming'],
            ['type' => 'same', 'text' => 'contests,'],
        ], $diff[1]);

        $diff = Utils::computeLcsDiff($line_b, $line_a);
        self::assertTrue($diff[0]);
        self::assertFalse($diff[2]);
        self::assertSame([
            ['type' => 'same', 'text' => 'DOMjudge'],
            ['type' => 'same', 'text' => 'is'],
            ['type' => 'same', 'text' => 'a'],
            ['type' => 'del', 'text' => 'very'],
            ['type' => 'del', 'text' => 'good'],
            ['type' => 'same', 'text' => 'system'],
            ['type' => 'same', 'text' => 'for'],
            ['type' => 'same', 'text' => 'running'],
            ['type' => 'same', 'text' => 'programming'],
            ['type' => 'same', 'text' => 'contests,'],
        ], $diff[1]);

        $diff = Utils::computeLcsDiff($line_a, $line_c);
        self::assertTrue($diff[0]);
        self::assertFalse($diff[2]);
        self::assertSame([
            ['type' => 'same', 'text' => 'DOMjudge'],
            ['type' => 'same', 'text' => 'is'],
            ['type' => 'del', 'text' => 'a'],
            ['type' => 'del', 'text' => 'system'],
            ['type' => 'same', 'text' => 'for'],
            ['type' => 'same', 'text' => 'running'],
            ['type' => 'ins', 'text' => 'some'],
            ['type' => 'same', 'text' => 'programming'],
            ['type' => 'same', 'text' => 'contests,'],
        ], $diff[1]);

        $diff = Utils::computeLcsDiff($line_a, $line_a);
        self::assertFalse($diff[0]);
        self::assertSame([['type' => 'same', 'text' => $line_a]], $diff[1]);
        self::assertFalse($diff[2]);
    }

    /**
     * Testing of the LCSdiff function with long strings
     */
    public function testComputeLcsDiffLonglines(): void
    {
        $line_a = "DOMjudge is a system for running programming contests,";
        $line_b = "This usually means that teams are on-site and have a fixed time period (mostly 5 hours) and one computer to solve a number of problems (mostly 8-12). Problems are solved by writing a program in one of the allowed languages, that reads input according to the problem input specification and writes the correct, corresponding output. The judging is done by submitting the source code of the solution to the jury. There the jury system automatically compiles and runs the program and compares the program output with the expected output. This software can be used to handle the submission and judging during such contests. It also handles feedback to the teams and communication on problems (clarification requests). It has web interfaces for the jury, the teams (their submissions and clarification requests) and the public (scoreboard).";

        $diff = Utils::computeLcsDiff($line_a, $line_b);
        self::assertTrue($diff[0]);
        self::assertContains(['type' => 'ins', 'text' => 'judging'], $diff[1]);
        self::assertTrue($diff[2]);
    }

    /**
     * Test that string is not cut when shorter or one longer than requested maximum
     */
    public function testCutStringNoop(): void
    {
        $string = 'Example string.';
        self::assertEquals($string, Utils::cutString($string, 70));
        self::assertEquals($string, Utils::cutString($string, 14));
        self::assertEquals($string, Utils::cutString($string, 15));
        self::assertEquals($string, Utils::cutString($string, 16));
    }

    /**
     * Test that string is cut when one longer than requested maximum
     */
    public function testCutStringCut(): void
    {
        $string = 'Example string.';
        self::assertEquals("Examp…", Utils::cutString($string, 5));
    }

    /**
     * Test that string is not cut when not longer than 1 over requested maximum,
     * counting multi-byte characters as one.
     */
    public function testCutStringNoopMB(): void
    {
        $string = '📍📍📍';
        self::assertEquals($string, Utils::cutString($string, 3));
        self::assertEquals($string, Utils::cutString($string, 2));
    }

    /**
     * Test that string is cut when one longer than requested maximum,
     * counting multi-byte characters as one.
     */
    public function testCutStringCutMB(): void
    {
        $string = '📍📍📍📍📍📍';
        self::assertEquals("📍📍📍…", Utils::cutString($string, 3));
        self::assertEquals("📍📍…", Utils::cutString($string, 2));
    }

    /**
     * Test image type png
     */
    public function testGetImageType(): void
    {
        $logo = __DIR__ . '/../../../public/images/teams/domjudge.jpg';
        $image = file_get_contents($logo);
        $error = null;

        $type = Utils::getImageType($image, $error);
        self::assertEquals('jpeg', $type);
        self::assertNull($error);
    }

    /**
     * Test image type with no implemented logic
     */
    public function testGetImageTypeNotImplemented(): void
    {
        $logo = __DIR__ . '/../../../public/images/DOMjudgelogo.svg';
        $image = file_get_contents($logo);
        $error = null;

        $type = Utils::getImageType($image, $error);
        self::assertFalse($type);
        self::assertEquals('Could not determine image information.', $error);
    }

    /**
     * Test image type with invalid image
     */
    public function testGetImageTypeError(): void
    {
        $image = 'Not really an image';
        $error = null;

        $type = Utils::getImageType($image, $error);
        self::assertFalse($type);
        self::assertEquals('Could not determine image information.', $error);
    }

    /**
     * test image thumbnail creation
     */
    #[DataProvider('provideImagesToThumb')]
    public function testGetImageThumb(string $imageLocation, string $mime) : void
    {
        $logo = __DIR__ . $imageLocation;
        $image = file_get_contents($logo);
        $error = null;
        $maxsize = 30;

        $thumb = Utils::getImageThumb($image, $maxsize, $error);
        self::assertNull($error);

        $data = getimagesizefromstring($thumb);
        self::assertEquals($maxsize, $data[0]);  // resized width
        self::assertEquals($mime, $data['mime']);
    }

    public static function provideImagesToThumb() : \Generator
    {
        yield ['/../../../public/images/teams/domjudge.jpg', 'image/jpeg'];
        yield ['/../../../public/js/cross.gif', 'image/gif'];
        yield ['/../../../public/js/hs.png', 'image/png'];
    }

    /**
     * Test image thumb with invalid image
     */
    public function testGetImageThumbError(): void
    {
        $image = 'Not really an image';
        $error = null;
        $maxsize = 30;

        $thumb = Utils::getImageThumb($image, $maxsize, $error);
        self::assertFalse($thumb);
        self::assertEquals('Could not determine image information.', $error);
    }

    /**
     * Test getting image size
     */
    #[DataProvider('provideTestGetImageSize')]
    public function testGetImageSize(string $filename, int $expectedWidth, int $expectedHeight): void
    {
        [$width, $height, $ratio] = Utils::getImageSize($filename);
        self::assertEquals($expectedWidth, $width);
        self::assertEquals($expectedHeight, $height);
        self::assertEquals($width / $height, $ratio);
    }

    public static function provideTestGetImageSize(): Generator
    {
        yield [__DIR__ . '/../../../public/js/hs.png', 181, 101];
        yield [__DIR__ . '/../../../public/images/teams/domjudge.jpg', 320, 200];
        yield [__DIR__ . '/../../../public/images/DOMjudgelogo.svg', 510, 1122];
    }

    /**
     * Test getting image size for SVGs with various viewBox formats
     */
    #[DataProvider('provideTestGetImageSizeSvgViewBox')]
    public function testGetImageSizeSvgViewBox(string $svgContent, int $expectedWidth, int $expectedHeight): void
    {
        $filename = tempnam(sys_get_temp_dir(), 'svg_test_');
        self::assertNotFalse($filename);
        file_put_contents($filename, $svgContent);
        try {
            [$width, $height, $ratio] = Utils::getImageSize($filename);
            self::assertEquals($expectedWidth, $width);
            self::assertEquals($expectedHeight, $height);
            self::assertEquals($width / $height, $ratio);
        } finally {
            unlink($filename);
        }
    }

    public static function provideTestGetImageSizeSvgViewBox(): Generator
    {
        yield 'space separated' => [
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 300"></svg>',
            400,
            300,
        ];
        yield 'comma and space separated' => [
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0, 0, 400,399.14230019493175"></svg>',
            400,
            399,
        ];
        yield 'comma separated without spaces' => [
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0,0,250,125"></svg>',
            250,
            125,
        ];
        yield 'leading/trailing and mixed whitespace' => [
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="  0 ,  0 , 640   480  "></svg>',
            640,
            480,
        ];
        yield 'fallback to width and height attributes' => [
            '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="80"></svg>',
            120,
            80,
        ];
    }

    public function testSanitizeSvg(): void
    {
        // SVG source: https://svg.enshrined.co.uk/
        $dirty = <<<EOF
            <?xml version="1.0" encoding="utf-8" ?>
            <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">
            <svg version="1.1" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" xml:space="preserve">
            <rect fill="url('http://example.com/benis.svg')" x="0" y="0" width="1000" height="1000"></rect>
            <rect fill="url('https://example.com/benis.svg')" x="0" y="0" width="1000" height="1000"></rect>
            <rect fill="  url(  ' https://example.com/benis.svg '  ) " x="0" y="0" width="1000" height="1000"></rect>
            <rect fill="url('ftp://192.168.2.1/benis.svg')" x="0" y="0" width="1000" height="1000"></rect>
            <rect fill="url('//example.com/benis.svg')" x="0" y="0" width="1000" height="1000"></rect>
            <rect fill="url('/benis.svg')" x="0" y="0" width="1000" height="1000"></rect>
            <rect fill="url('#benis.svg')" x="0" y="0" width="1000" height="1000"></rect>
            <g id="righteye" class="eye">
                <path id="iris-2" data-name="iris" class="cls-4" d="M241.4,143.6s18.5,11.9,36,7.1,29.6-15.8,27.2-24.6c-1.7-6-9.8-9.4-20.3-9.4a59.21,59.21,0,0,0-15.6,2.2,37.44,37.44,0,0,0-12.4,6.4,60.14,60.14,0,0,0-14.9,18.3" transform="translate(-9.7 -9.3)"/>
                <path id="lid" class="cls-11" d="M304.5,124.4c-1.7-6-9.8-9.4-20.3-9.4a59.21,59.21,0,0,0-15.6,2.2,37.44,37.44,0,0,0-12.4,6.4,61.21,61.21,0,0,0-14.9,18.1" transform="translate(-9.7 -9.3)"/>
                <path id="pupil-2" data-name="pupil" class="cls-12" d="M256.7,126.1c2.5,9.2,11,14.8,18.9,12.6s12.3-11.4,9.8-20.6a16.59,16.59,0,0,0-1.2-3.1,59.21,59.21,0,0,0-15.6,2.2,37.44,37.44,0,0,0-12.4,6.4,9.23,9.23,0,0,0,.5,2.5" transform="translate(-9.7 -9.3)"/>
                <path id="eyelash-2" data-name="eyelash" class="cls-13" d="M302.9,122.3c7.7,2.5,17-5,20.8-16.8M292,115.7c7.6,2.8,17.2-4.4,21.4-16M277,115.1c8.1-.3,14.3-10.5,13.9-22.8" transform="translate(-9.7 -9.3)"/>
                <path id="reflection-2" data-name="reflection" class="cls-14" d="M271.1,127.1c0,3.6-2.6,6.5-5.8,6.5s-5.8-2.9-5.8-6.5,2.6-6.4,5.8-6.4,5.8,2.9,5.8,6.4" transform="translate(-9.7 -9.3)"/>
            </g>
                <a href="javascript:alert(2)">test 1</a>
                <a xlink:href="javascript:alert(2)">test 2</a>
                <a href="#test3">test 3</a>
                <a xlink:href="#test">test 4</a>

                <a href="data:data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' onload='alert(88)'%3E%3C/svg%3E">test 5</a>
                <a xlink:href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' onload='alert(88)'%3E%3C/svg%3E">test 6</a>
                <use xlink:href="defs.svg#icon-1"/>
                <line onload="alert(2)" fill="none" stroke="#000000" stroke-miterlimit="10" x1="119" y1="84.5" x2="454" y2="84.5"/>
            <line fill="none" stroke="#000000" stroke-miterlimit="10" x1="111.212" y1="102.852" x2="112.032" y2="476.623"/>
            <line fill="none" stroke="#000000" stroke-miterlimit="10" x1="198.917" y1="510.229" x2="486.622" y2="501.213"/>
            <line fill="none" stroke="#000000" stroke-miterlimit="10" x1="484.163" y1="442.196" x2="89.901" y2="60.229"/>
            <line fill="none" stroke="#000000" stroke-miterlimit="10" x1="101.376" y1="478.262" x2="443.18" y2="75.803"/>
            <line fill="none" stroke="#000000" stroke-miterlimit="10" x1="457.114" y1="126.623" x2="458.753" y2="363.508"/>
            <this>shouldn't be here</this>
            <script>alert(1);</script>
            <line fill="none" stroke="#000000" stroke-miterlimit="10" x1="541.54" y1="299.573" x2="543.179" y2="536.458"/>

            </svg>
            EOF;
        $clean = Utils::sanitizeSvg($dirty);
        self::assertFalse(str_contains($clean, "script"));
        self::assertFalse(str_contains($clean, "alert"));
        self::assertFalse(str_contains($clean, "shouldn't be here"));
        self::assertFalse(str_contains($clean, "example.com"));
        self::assertTrue(str_contains($clean, '</svg>'));
    }

    /**
     * Test that the wrapUnquoted function returns the correct result
     */
    public function testWrapUnquotedSingleLineUnquoted(): void
    {
        $text = "This is an example text.";
        self::assertEquals($text, Utils::wrapUnquoted($text));
    }

    /**
     * Test that the wrapUnquoted function returns the correct result with a
     * long line
     */
    public function testWrapUnquotedLongLineUnquoted(): void
    {
        $text = "This is an example text.";
        $result = "This is an
example
text.";
        self::assertEquals($result, Utils::wrapUnquoted($text, 10));
    }

    /**
     * Test that the wrapUnquoted function returns the correct result with a
     * long quoted line
     */
    public function testWrapUnquotedLongLineWithQuoted(): void
    {
        $text = "> > This is an example text.
> And another long line appears here.
> Also a shorter line.
> Short.

This is the unquoted part.
> Really?
Yes.

By the way, pi > 3.
Just so you know";
        $result = "> > This is an example text.
> And another long line appears here.
> Also a shorter line.
> Short.

This is
the
unquoted
part.
> Really?
Yes.

By the
way, pi >
3.
Just so
you know";
        self::assertEquals($result, Utils::wrapUnquoted($text, 10));
    }

    /**
     * Test that the wrapUnquoted function returns the correct result with a
     * long quoted line with a custom quote character
     */
    public function testWrapUnquotedLongLineWithQuotedCustomQuoteCharacter(): void
    {
        $text = "# This is an example text.
# And another long line appears here.

> This is the unquoted part.

";
        $result = "# This is an example text.
# And another long line appears here.

> This is
the
unquoted
part.";
        self::assertEquals($result, Utils::wrapUnquoted($text, 10, '#'));
    }

    /**
     * Test that the startsWith function returns the correct result
     */
    public function testStartsWith(): void
    {
        $text = "The quick brown fox jumped over the lazy dog.";
        $start = "The quick";
        self::assertTrue(Utils::startsWith($text, $start));
        self::assertTrue(Utils::startsWith($start, $start));
        self::assertFalse(Utils::startsWith($start, $text));
    }

    /**
     * Test that the endsWith function returns the correct result
     */
    public function testEndsWith(): void
    {
        $text = "The quick brown fox jumped over the lazy dog.";
        $end = "lazy dog.";
        self::assertTrue(Utils::endsWith($text, $end));
        self::assertTrue(Utils::endsWith($end, $end));
        self::assertFalse(Utils::endsWith($end, $text));
    }

    /**
     * Test that the generatePassword function generates a valid password (when
     * using more entropy)
     */
    public function testGeneratePasswordMoreEntropy(): void
    {
        $passes = [];
        $onlyCorrectChars = true;
        for ($i=0; $i < 100; ++$i) {
            $pass = Utils::generatePassword();
            $onlyCorrectChars = $onlyCorrectChars && preg_match('/^[a-zA-Z0-9_-]+$/', $pass);
            $passes[] = $pass;
        }

        self::assertEquals(1, max(array_count_values($passes)));
        self::assertEquals(32, min(array_map(strlen(...), $passes)));
        self::assertEquals(32, max(array_map(strlen(...), $passes)));
        self::assertTrue($onlyCorrectChars);
    }

    /**
     * Test that the generatePassword function generates a valid password when
     * using less entropy
     */
    public function testGeneratePasswordWithLessEntropy(): void
    {
        $passes = [];
        $onlyalnum = true;
        $containsforbidden = false;
        for ($i=0; $i < 100; ++$i) {
            $pass = Utils::generatePassword(false);
            $onlyalnum = $onlyalnum && ctype_alnum($pass);
            $containsforbidden = $containsforbidden || preg_match('/o01l[A-Z]/', $pass);
            $passes[] = $pass;
        }

        self::assertEquals(1, max(array_count_values($passes)));
        self::assertEquals(12, min(array_map(strlen(...), $passes)));
        self::assertEquals(12, max(array_map(strlen(...), $passes)));
        self::assertTrue($onlyalnum);
        self::assertFalse($containsforbidden);
    }

    /**
     * Test that PHP ini values for bytes are converted correctly.
     */
    public function testPhpiniToBytes(): void
    {
        self::assertEquals(100, Utils::phpiniToBytes('100'));
        self::assertEquals(100*1024**3, Utils::phpiniToBytes('100g'));
        self::assertEquals(120*1024**2, Utils::phpiniToBytes('120m'));
        self::assertEquals(1*1024, Utils::phpiniToBytes('1k'));
        self::assertEquals(1*1024, Utils::phpiniToBytes('1K'));
        self::assertEquals(20*1024**3, Utils::phpiniToBytes('20G'));
        self::assertEquals(12*1024**2, Utils::phpiniToBytes('12M'));
    }

    /**
     * Test that we get the correct table name for an entity
     */
    public function testTableForEntity(): void
    {
        $entity = new TeamAffiliation();
        self::assertEquals('team_affiliation', Utils::tableForEntity($entity));
    }

    /**
     * Test that returning a binary file sets correct header
     */
    public function testStreamAsBinaryFile(): void
    {
        $content = 'The quick brown fox jumps over the lazy dog.';
        $filename = 'foxdog.txt';
        $length = strlen($content);

        $response = Utils::StreamAsBinaryFile($content, $filename)->__toString();

        self::assertMatchesRegularExpression('#Content-Disposition:\s+attachment; filename="' . str_replace('.', '\.', $filename) . '"#', $response);
        self::assertMatchesRegularExpression("#Content-Type:\s+application/octet-stream#", $response);
        self::assertMatchesRegularExpression("#Content-Length:\s+$length#", $response);
        self::assertMatchesRegularExpression("#Content-Transfer-Encoding:\s+binary#", $response);
    }

    /**
     * Test Tab Separated Value encoding
     */
    public function testToTsvField(): void
    {
        self::assertEquals('team name', Utils::toTsvField('team name'));
        self::assertEquals('Team,,, name', Utils::toTsvField('Team,,, name'));
        self::assertEquals('team\\nname', Utils::toTsvField("team\nname"));
        self::assertEquals('team\\tname\\nexample\\t', Utils::toTsvField("team\tname\nexample\t"));
        self::assertEquals('team\\r\\nname', Utils::toTsvField("team\r\nname"));
        self::assertEquals('tea\\\\mname', Utils::toTsvField("tea\\mname"));
        self::assertEquals('team nåme…', Utils::toTsvField("team nåme…"));
        self::assertEquals('team🎈name', Utils::toTsvField("team🎈name"));
    }

    /**
     * Test Tab Separated Value parsing
     */
    public function testParseTsvLine(): void
    {
        $bs  = "\\";
        $tab = "\t";
        self::assertEquals(["team name", "rank"], Utils::parseTsvLine("team name".$tab."rank"));
        self::assertEquals(["team\tname\t", "rank"], Utils::parseTsvLine("team".$bs."t"."name".$bs."t".$tab."rank"));
        self::assertEquals(["team\nname\r", "rank"], Utils::parseTsvLine("team".$bs."n"."name".$bs."r".$tab."rank"));
        self::assertEquals(["team\\name\\", "rank"], Utils::parseTsvLine("team".$bs.$bs."name".$bs.$bs.$tab."rank"));
        self::assertEquals([$bs], Utils::parseTsvLine($bs.$bs));
        self::assertEquals([$bs."t"], Utils::parseTsvLine($bs.$bs."t"));
        self::assertEquals(["Team,,, name"], Utils::parseTsvLine("Team,,, name\n"));
        self::assertEquals(["Team", "", "", " nm "], Utils::parseTsvLine("Team".$tab.$tab.$tab." nm \r\n"));
        self::assertEquals(["tea\\mname", "rank"], Utils::parseTsvLine("tea".$bs.$bs."mname".$tab."rank"));
        self::assertEquals(["team nåme…", "rank"], Utils::parseTsvLine("team nåme…".$tab."rank"));
        self::assertEquals(["team🎈name", "rank"], Utils::parseTsvLine("team🎈name".$tab."rank"));
    }

    /**
     * Test that reindexing an array works
     */
    public function testReindex(): void
    {
        $input = [1, 2, 3];
        $expectedOutput = [2 => 1, 4 => 2, 6 => 3];
        $doubled = static fn(int $item): int => $item * 2;
        self::assertEquals($expectedOutput, Utils::reindex($input, $doubled));
    }

    /**
     * Test that reindexing an array works on arrays with key=>value
     */
    public function testReindexKeyValue(): void
    {
        $input = ['a' => 10, 'b' => 5];
        $expectedOutput = [101030 => 10, 5515 => 5];
        $tripled = static fn($item): string => strval($item) . strval($item) . strval($item * 3);
        self::assertEquals($expectedOutput, Utils::reindex($input, $tripled));
    }

    /**
     * Test that reindexing an array works on arrays with key=>value and string values
     */
    public function testReindexKeyValueString(): void
    {
        $input = ['a' => 'A', 'b' => 'B'];
        $expectedOutput = ['AA' => 'A', 'BB' => 'B'];
        $stringDouble = static fn($item): string => strval($item) . strval($item);
        self::assertEquals($expectedOutput, Utils::reindex($input, $stringDouble));
    }

    public function testObFlushIfPossible(): void
    {
        $flushed = '';
        ob_start(static function (string $chunk) use (&$flushed): string {
            $flushed .= $chunk;
            return '';
        });
        try {
            echo 'streamed-chunk';
            self::assertTrue(Utils::ob_flush_if_possible());
            self::assertSame('streamed-chunk', $flushed);
        } finally {
            ob_end_clean();
        }

        ob_start(flags: PHP_OUTPUT_HANDLER_REMOVABLE);
        try {
            echo 'buffered-chunk';
            self::assertFalse(Utils::ob_flush_if_possible());
            self::assertSame('buffered-chunk', ob_get_contents());
        } finally {
            ob_get_clean();
        }
    }

    public function testObFlushIfPossibleWithoutActiveBuffer(): void
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $code = sprintf(
            'require %s; while (ob_get_level() > 0) { ob_end_clean(); } '
            . 'set_error_handler(static function (int $severity, string $message): never { throw new ErrorException($message, 0, $severity); }); '
            . 'var_export(\App\Utils\Utils::ob_flush_if_possible());',
            var_export($autoload, true)
        );
        $cmd = sprintf('%s -r %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($code));
        exec($cmd, $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));
        self::assertSame('false', implode("\n", $output));
    }
}
