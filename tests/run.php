<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

// dynamic property deprecations (PHP 8.2+) are not tested here
error_reporting(E_ALL & ~E_DEPRECATED);

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());
require_once 'IO/HEVC.php';

$failed = 0;
$passed = 0;

function check($name, $expect, $actual) {
    global $failed, $passed;
    if ($expect === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name".PHP_EOL;
    echo "  expect: ".var_export($expect, true).PHP_EOL;
    echo "  actual: ".var_export($actual, true).PHP_EOL;
}

// "0101 1..." bit string => bytes (zero padded)
function bits2bytes($s) {
    $s = str_replace(' ', '', $s);
    $s = str_pad($s, (int)ceil(strlen($s) / 8) * 8, '0');
    $o = '';
    foreach (str_split($s, 8) as $b) {
        $o .= chr(bindec($b));
    }
    return $o;
}

// insert emulation prevention bytes
function epb($rbsp) {
    $o = '';
    $z = 0;
    foreach (str_split($rbsp) as $c) {
        if (($z >= 2) && (ord($c) <= 3)) {
            $o .= "\x03";
            $z = 0;
        }
        $o .= $c;
        $z = ($c === "\0") ? ($z + 1) : 0;
    }
    return $o;
}

// profile_tier_level (profilePresentFlag=1, maxNumSubLayersMinus1=0)
// $flags43: 43 bits after general_frame_only_constraint_flag
function ptl($idc, $compat, $flags43) {
    return '00 0 '.sprintf('%05b', $idc).sprintf('%032b', $compat).'1 0 0 1'.
        $flags43.'0'.sprintf('%08b', 93);
}

// VPS NAL unit with start code
function vps($ptl) {
    $s = '0000 1 1 000000 000 1'.str_repeat('1', 16).$ptl.'0'.'1';
    return "\0\0\0\1"."\x40\x01".epb(bits2bytes($s));
}

function parseHEVC($data) {
    $hevc = new IO_HEVC();
    try {
        $hevc->parse($data);
    } catch (Exception $e) {
        return $e->getMessage();
    }
    return $hevc;
}

function dumpOf($hevc) {
    ob_start();
    $hevc->dump();
    return ob_get_clean();
}

/*
 * profile_tier_level: general_reserved_zero_bit (profile_idc 0, 6)
 */
foreach (array(0, 6) as $idc) {
    $hevc = parseHEVC(vps(ptl($idc, 0, str_repeat('0', 43))));
    check("ptl reserved_zero_bit idc:$idc parse", true, is_object($hevc));
    if (is_object($hevc)) {
        $ptl = $hevc->getNALByType(32)->unit->profile_tier_level;
        check("ptl reserved_zero_bit idc:$idc", 0, $ptl->general_reserved_zero_bit);
        check("ptl reserved_zero_bit idc:$idc level_idc", 93, $ptl->general_level_idc);
    }
}

/*
 * profile_tier_level dump: general_max_422chroma_constraint_flag (profile_idc 4)
 */
$hevc = parseHEVC(vps(ptl(4, 1 << (31 - 4), "000100000".str_repeat("0", 34))));
check("ptl 422chroma parse", 1, $hevc->getNALByType(32)->unit->profile_tier_level->general_max_422chroma_constraint_flag);
check("ptl 422chroma dump", true, strpos(dumpOf($hevc), "general_max_422chroma_constraint_flag:1 general_max_420chroma_constraint_flag:0") !== false);

/*
 * IO_HEVC_ProfileTierLevel file name (psr-0 autoload, old file name, SPS.php alone)
 */
// run $code in a child php with the repo and the current include_path, return stdout
function childPHP($code) {
    global $root;
    $cmd = escapeshellarg(PHP_BINARY).' -d error_reporting=0 -d include_path='.
        escapeshellarg(get_include_path()).' -r '.escapeshellarg($code).' '.escapeshellarg($root);
    return shell_exec($cmd);
}
$psr0 = 'spl_autoload_register(function ($c) { $f = $GLOBALS["argv"][1]."/".str_replace("_", "/", $c).".php"; '.
    'if (is_file($f)) { require $f; } }); ';
check('ptl psr-0 autoload', 'yes',
      childPHP($psr0.'echo class_exists("IO_HEVC_ProfileTierLevel") ? "yes" : "no";'));
check('ptl old file name', 'yes',
      childPHP('require_once "IO/HEVC/ProfleTierLevel.php"; require_once "IO/HEVC/ProfileTierLevel.php"; '.
               'require_once "IO/HEVC.php"; echo class_exists("IO_HEVC_ProfileTierLevel", false) ? "yes" : "no";'));
check('ptl from SPS.php', 'yes',
      childPHP('require_once "IO/HEVC/NAL/SPS.php"; echo class_exists("IO_HEVC_ProfileTierLevel", false) ? "yes" : "no";'));

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
