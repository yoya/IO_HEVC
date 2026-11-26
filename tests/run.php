<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

error_reporting(E_ALL);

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
 * profile_tier_level with sub-layers (vps_max_sub_layers_minus1 > 0)
 */
// VPS with vps_max_sub_layers_minus1=$n, $ptl bits, vps_sub_layer_ordering_info_present_flag=1
function vpsSub($n, $ptl) {
    $s = '0000 1 1 000000 '.sprintf('%03b', $n).' 1'.str_repeat('1', 16).$ptl.'1'.'1';
    return "\0\0\0\1"."\x40\x01".epb(bits2bytes($s));
}
$general = ptl(1, 1 << (31 - 1), str_repeat('0', 43));  // general_level_idc=93
// no sub-layer profile/level present: only flags and reserved_zero_2bits
$hevc = parseHEVC(vpsSub(1, $general.'0 0'.str_repeat('00', 7)));
check('ptl sub-layers none parse', true, is_object($hevc));
if (is_object($hevc)) {
    $vps = $hevc->getNALByType(32)->unit;
    check('ptl sub-layers none', array(array()), $vps->profile_tier_level->sub_layers);
    check('ptl sub-layers none next field', 1, $vps->vps_sub_layer_ordering_info_present_flag);
}
// sub-layer 0: profile (idc 4, 422chroma=1) and level 64, sub-layer 1: level 60 only
$sub0 = '01 1 00100'.sprintf('%032b', 1 << (31 - 4)).'1 0 0 1'.'000100000'.str_repeat('0', 34).'1'.sprintf('%08b', 64);
$sub1 = sprintf('%08b', 60);
$hevc = parseHEVC(vpsSub(2, $general.'1 1 0 1'.str_repeat('00', 6).$sub0.$sub1));
check('ptl sub-layers parse', true, is_object($hevc));
if (is_object($hevc)) {
    $vps = $hevc->getNALByType(32)->unit;
    $ptl = $vps->profile_tier_level;
    check('ptl sub-layers general_level_idc', 93, $ptl->general_level_idc);
    check('ptl sub-layers present flags', array(array(1, 0), array(1, 1)),
          array($ptl->sub_layer_profile_present_flag, $ptl->sub_layer_level_present_flag));
    $s0 = $ptl->sub_layers[0];
    check('ptl sub-layer 0', array(1, 1, 4, 1, 1, 0, 1, 64),
          array($s0['sub_layer_profile_space'], $s0['sub_layer_tier_flag'], $s0['sub_layer_profile_idc'],
                $s0['sub_layer_profile_compatibility_flag'][4], $s0['sub_layer_progressive_source_flag'],
                $s0['sub_layer_max_12bit_constraint_flag'], $s0['sub_layer_max_422chroma_constraint_flag'],
                $s0['sub_layer_level_idc']));
    check('ptl sub-layer 0 inbld_flag', 1, $s0['sub_layer_inbld_flag']);
    check('ptl sub-layer 1', array('sub_layer_level_idc' => 60), $ptl->sub_layers[1]);
    check('ptl sub-layers next field', 1, $vps->vps_sub_layer_ordering_info_present_flag);
    $out = dumpOf($hevc);
    foreach (array("        sub_layer[0]:\n            sub_layer_profile_space:1 sub_layer_tier_flag:1 sub_layer_profile_idc:4\n",
                   "            sub_layer_max_422chroma_constraint_flag:1 sub_layer_max_420chroma_constraint_flag:0",
                   "            sub_layer_inbld_flag:1\n            sub_layer_level_idc:64\n",
                   "        sub_layer[1]:\n            sub_layer_level_idc:60\n") as $line) {
        check('ptl sub-layers dump '.trim(strtok($line, "\n")), true, strpos($out, $line) !== false);
    }
}

/*
 * profile_tier_level: Main 10 one_picture_only_constraint_flag (profile_idc 2), profile_idc 11
 */
$hevc = parseHEVC(vps(ptl(2, 1 << (31 - 2), '0000000'.'1'.str_repeat('0', 35))));
check('ptl idc:2 one_picture_only parse', true, is_object($hevc));
if (is_object($hevc)) {
    $ptl = $hevc->getNALByType(32)->unit->profile_tier_level;
    check('ptl idc:2 one_picture_only', array(1, 0, 93),
          array($ptl->general_one_picture_only_constraint_flag, $ptl->general_inbld_flag, $ptl->general_level_idc));
    check('ptl idc:2 one_picture_only dump', true,
          strpos(dumpOf($hevc), "        general_one_picture_only_constraint_flag:1\n        general_inbld_flag:0\n") !== false);
}
// idc 11: constraint flags with max_14bit_constraint_flag=1, inbld_flag
$hevc = parseHEVC(vps(ptl(11, 1 << (31 - 11), '000000001'.'1'.str_repeat('0', 33))));
check('ptl idc:11 parse', true, is_object($hevc));
if (is_object($hevc)) {
    $ptl = $hevc->getNALByType(32)->unit->profile_tier_level;
    check('ptl idc:11', array(1, 1, 0, 93),
          array($ptl->general_lower_bit_rate_constraint_flag, $ptl->general_max_14bit_constraint_flag,
                $ptl->general_inbld_flag, $ptl->general_level_idc));
    $out = dumpOf($hevc);
    check('ptl idc:11 dump', true,
          strpos($out, "        general_max_14bit_constraint_flag:1\n        general_inbld_flag:0\n") !== false);
}
// sub-layer with profile_idc 2 and one_picture_only_constraint_flag=1, level 30
$sub0 = '00 0 00010'.sprintf('%032b', 1 << (31 - 2)).'1 0 0 1'.'0000000'.'1'.str_repeat('0', 35).'0'.sprintf('%08b', 30);
$hevc = parseHEVC(vpsSub(1, $general.'1 1'.str_repeat('00', 7).$sub0));
check('ptl sub-layer idc:2 parse', true, is_object($hevc));
if (is_object($hevc)) {
    $vps = $hevc->getNALByType(32)->unit;
    $s0 = $vps->profile_tier_level->sub_layers[0];
    check('ptl sub-layer idc:2', array(2, 1, 0, 30),
          array($s0['sub_layer_profile_idc'], $s0['sub_layer_one_picture_only_constraint_flag'],
                $s0['sub_layer_inbld_flag'], $s0['sub_layer_level_idc']));
    check('ptl sub-layer idc:2 next field', 1, $vps->vps_sub_layer_ordering_info_present_flag);
    check('ptl sub-layer idc:2 dump', true,
          strpos(dumpOf($hevc), "            sub_layer_one_picture_only_constraint_flag:1\n            sub_layer_inbld_flag:0\n") !== false);
}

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

/*
 * no PHP 8.2+ dynamic property deprecations in the sample output
 */
$nal = "\x40\x01".epb(bits2bytes('0000 1 1 000000 000 1'.str_repeat('1', 16).
                                   ptl(1, 1 << (31 - 1), str_repeat('0', 43)).'0'.'1'));
$tmp = tempnam(sys_get_temp_dir(), 'hevc');
file_put_contents($tmp, "\0\0\0\1".$nal);
foreach (array('hevcnalu.php -t 32' => $nal, 'hevcdump.php' => null) as $sample => $expect) {
    list($script, $args) = array_pad(explode(' ', $sample, 2), 2, '');
    $cmd = escapeshellarg(PHP_BINARY).' -d error_reporting=-1 -d display_errors=stdout -d log_errors=0'.
        ' -d include_path='.escapeshellarg(get_include_path()).' '.
        escapeshellarg($root.'/sample/'.$script).' -f '.escapeshellarg($tmp).' '.$args;
    $out = shell_exec($cmd);
    if (is_null($expect)) {
        check("$script no deprecation", false, strpos($out, 'Deprecated') !== false);
        check("$script output", true, strpos($out, 'nal_unit_type:32(VPS_NUT)') !== false);
    } else {
        check("$script raw output", bin2hex($expect), bin2hex($out));
    }
}
unlink($tmp);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
