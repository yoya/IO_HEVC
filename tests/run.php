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

/*
 * test data (tests/data/make.php)
 */
$datadir = $root.'/tests/data';

function checkThrows($name, $func) {
    global $failed, $passed;
    try {
        $func();
    } catch (Exception $e) {
        $passed++;
        return $e;
    }
    $failed++;
    echo "FAIL: $name (no exception)".PHP_EOL;
    return null;
}

// warnings and notices in this process are failures
$warnings = array();
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    global $warnings;
    $warnings []= "$errstr at $errfile:$errline";
    return true;
});

// run php in a child process with a time limit, returns [status, stdout, stderr]
function runPHP($args, $stdin = '') {
    global $root;
    $cmd = array('timeout', '20', PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0',
                 '-d', 'error_reporting='.E_ALL, '-d', 'include_path='.get_include_path());
    $cmd = implode(' ', array_map('escapeshellarg', array_merge($cmd, $args)));
    $proc = proc_open($cmd, array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')), $pipes, $root);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return array(proc_close($proc), $stdout, $stderr);
}

// [nal_unit_type, nuh_layer_id, nuh_temporal_id_plus1, _offset, _length] of every NAL unit
function nalSummary($hevc) {
    $list = array();
    foreach ($hevc->nalList as $nal) {
        $h = $nal->header;
        check("forbidden_zero_bit ".$nal->_offset, 0, $h['forbidden_zero_bit']);
        $list []= array($h['nal_unit_type'], $h['nuh_layer_id'], $h['nuh_temporal_id_plus1'], $nal->_offset, $nal->_length);
    }
    return $list;
}
// selected profile_tier_level properties
function ptlFields($ptl, $names) {
    $values = array();
    foreach ($names as $name) {
        $values[$name] = $ptl->$name;
    }
    return $values;
}
function spsFields($sps) {
    $names = array('sps_video_parameter_set_id', 'sps_max_sub_layers_minus1', 'sps_temporal_id_nesting_flag',
                   'ps_seq_parameter_set_id', 'chroma_format_idc', 'pic_width_in_luma_samples',
                   'pic_height_in_luma_samples', 'conformance_window_flag', 'bit_depth_luma_minus8',
                   'bit_depth_chroma_minus8', 'log2_max_pic_order_cnt_lsb_minus4',
                   'sps_sub_layer_ordering_info_present_flag');
    $values = array();
    foreach ($names as $name) {
        $values []= $sps->$name;
    }
    return $values;
}
$generalNames = array('general_profile_space', 'general_tier_flag', 'general_profile_idc',
                      'general_progressive_source_flag', 'general_interlaced_source_flag',
                      'general_non_packed_constraint_flag', 'general_frame_only_constraint_flag', 'general_level_idc');
function compatFlags($js) {
    $flags = array_fill(0, 32, 0);
    foreach ($js as $j) {
        $flags[$j] = 1;
    }
    return $flags;
}

/*
 * main.hevc: AUD, VPS, SPS, PPS, prefix SEI, IDR (emulation prevention bytes), TRAIL_R (temporal id 1)
 */
$data = file_get_contents("$datadir/main.hevc");
$hevc = parseHEVC($data);
check('main.hevc parse', true, is_object($hevc));
// NAL units start after each start code; a 4 byte start code's zero_byte is not part of the previous NAL unit
check('main.hevc NAL units', array(
    array(35, 0, 1, 5, 3),
    array(32, 0, 1, 12, 24),
    array(33, 0, 1, 39, 29),
    array(34, 0, 1, 71, 4),
    array(39, 0, 1, 79, 7),
    array(19, 0, 1, 89, 13),
    array(1,  0, 2, 106, 8),
), nalSummary($hevc));
check('main.hevc raw AUD', "\x46\x01\x50", $hevc->getNALRawDataByType(35));
check('main.hevc raw PPS', "\x44\x01\xc0\x40", $hevc->getNALRawDataByType(34));
check('main.hevc raw SEI', "\x4e\x01\x05\x02\xab\xcd\x80", $hevc->getNALRawDataByType(39));
check('main.hevc raw IDR (with emulation prevention)', "\x26\x01\xaf\x00\x00\x03\x00\x00\x03\x01\x02\x03\x80",
      $hevc->getNALRawDataByType(19));
check('main.hevc raw TRAIL_R', "\x02\x02\xd0\x00\x00\x03\x02\x80", $hevc->getNALRawDataByType(1));
check('main.hevc raw VPS', substr($data, 12, 24), $hevc->getNALRawDataByType(32));
check('main.hevc missing type', null, $hevc->getNALByType(36));
check('main.hevc missing type raw', null, $hevc->getNALRawDataByType(36));
check('main.hevc unknown unit class', 'IO_HEVC_NAL_Unknown', get_class($hevc->getNALByType(19)->unit));
check('main.hevc PPS unit class', 'IO_HEVC_NAL_PPS', get_class($hevc->getNALByType(34)->unit));
$vps = $hevc->getNALByType(32)->unit;
check('main.hevc VPS', array(0, 1, 1, 0, 0, 1, 1),
      array($vps->vps_video_parameter_set_id, $vps->vps_base_layer_internal_flag, $vps->vps_base_layer_available_flag,
            $vps->vps_max_layers_minus1, $vps->vps_max_sub_layers_minus1, $vps->vps_temporal_id_nesting_flag,
            $vps->vps_sub_layer_ordering_info_present_flag));
$mainGeneral = array('general_profile_space' => 0, 'general_tier_flag' => 0, 'general_profile_idc' => 1,
                     'general_progressive_source_flag' => 1, 'general_interlaced_source_flag' => 0,
                     'general_non_packed_constraint_flag' => 0, 'general_frame_only_constraint_flag' => 1,
                     'general_level_idc' => 123);
check('main.hevc VPS ptl', $mainGeneral, ptlFields($vps->profile_tier_level, $generalNames));
check('main.hevc VPS ptl compat', compatFlags(array(1, 2)), $vps->profile_tier_level->general_profile_compatibility_flag);
// compatibility flag 2 (Main 10): general_one_picture_only_constraint_flag is present
check('main.hevc VPS ptl one_picture_only / inbld', array(0, 0),
      array($vps->profile_tier_level->general_one_picture_only_constraint_flag, $vps->profile_tier_level->general_inbld_flag));
check('main.hevc VPS ptl no sub-layers', array(array(), array(), array()),
      array($vps->profile_tier_level->sub_layer_profile_present_flag, $vps->profile_tier_level->sub_layer_level_present_flag,
            $vps->profile_tier_level->sub_layers));
$sps = $hevc->getNALByType(33)->unit;
check('main.hevc SPS', array(0, 0, 1, 0, 1, 1920, 1088, 1, 0, 0, 4, 1), spsFields($sps));
check('main.hevc SPS conformance window', array(0, 0, 0, 4),
      array($sps->conf_win_left_offset, $sps->conf_win_right_offset, $sps->conf_win_top_offset, $sps->conf_win_bottom_offset));
check('main.hevc SPS no separate_colour_plane_flag', false, isset($sps->separate_colour_plane_flag));
check('main.hevc SPS ptl', $mainGeneral, ptlFields($sps->profile_tier_level, $generalNames));
$out = dumpOf($hevc);
foreach (array("    forbidden_zero_bit:0 nal_unit_type:35((unknown))\n",
               "    forbidden_zero_bit:0 nal_unit_type:32(VPS_NUT)\n    nuh_layer_id:0 nuh_temporal_id_plus1:1\nunit:\n    vps_video_parameter_set_id:0",
               "        general_profile_compatibility_flag: 01100000 00000000 00000000 00000000\n",
               "        general_level_idc:123\n",
               "    pic_width_in_luma_samples:1920 pic_height_in_luma_samples:1088\n",
               "    conf_win_top_offset:0 conf_win_bottom_offset:4\n",
               "    log2_max_pic_order_cnt_lsb_minus4:4\n",
               "nal_unit_type:34(PPS_NUT)\n",
               "nal_unit_type:39(PREFIX_SEI_NUT)\n",
               "nal_unit_type:19(IDR_W_RADL)\n",
               "    nuh_layer_id:0 nuh_temporal_id_plus1:2\n") as $line) {
    check('main.hevc dump '.trim(strtok($line, "\n")), true, strpos($out, $line) !== false);
}
check('main.hevc dump header count', 7, substr_count($out, "header:\n"));

/*
 * main10_sublayers.hevc: Main 10, 3 temporal sub-layers in VPS and SPS
 */
$hevc = parseHEVC(file_get_contents("$datadir/main10_sublayers.hevc"));
check('main10 parse', true, is_object($hevc));
check('main10 NAL units', array(
    array(32, 0, 1, 4, 43),
    array(33, 0, 1, 51, 45),
    array(34, 0, 1, 100, 4),
), nalSummary($hevc));
$main10General = array('general_profile_space' => 0, 'general_tier_flag' => 0, 'general_profile_idc' => 2,
                       'general_progressive_source_flag' => 1, 'general_interlaced_source_flag' => 0,
                       'general_non_packed_constraint_flag' => 0, 'general_frame_only_constraint_flag' => 1,
                       'general_level_idc' => 93);
$sub0 = array('sub_layer_profile_space' => 0, 'sub_layer_tier_flag' => 0, 'sub_layer_profile_idc' => 2,
              'sub_layer_profile_compatibility_flag' => compatFlags(array(2)),
              'sub_layer_progressive_source_flag' => 1, 'sub_layer_interlaced_source_flag' => 0,
              'sub_layer_non_packed_constraint_flag' => 0, 'sub_layer_frame_only_constraint_flag' => 1,
              'sub_layer_one_picture_only_constraint_flag' => 1, 'sub_layer_inbld_flag' => 1,
              'sub_layer_level_idc' => 90);
foreach (array('VPS' => 32, 'SPS' => 33) as $name => $type) {
    $ptl = $hevc->getNALByType($type)->unit->profile_tier_level;
    check("main10 $name ptl", $main10General, ptlFields($ptl, $generalNames));
    check("main10 $name ptl maxNumSubLayersMinus1", 2, $ptl->maxNumSubLayersMinus1);
    check("main10 $name ptl one_picture_only / inbld", array(0, 0),
          array($ptl->general_one_picture_only_constraint_flag, $ptl->general_inbld_flag));
    check("main10 $name ptl present flags", array(array(1, 0), array(1, 1)),
          array($ptl->sub_layer_profile_present_flag, $ptl->sub_layer_level_present_flag));
    check("main10 $name ptl sub_layers", array($sub0, array('sub_layer_level_idc' => 60)), $ptl->sub_layers);
}
$vps = $hevc->getNALByType(32)->unit;
check('main10 VPS', array(1, 2, 1), array($vps->vps_video_parameter_set_id, $vps->vps_max_sub_layers_minus1,
                                         $vps->vps_sub_layer_ordering_info_present_flag));
check('main10 SPS', array(1, 2, 1, 2, 1, 64, 64, 0, 2, 2, 0, 1), spsFields($hevc->getNALByType(33)->unit));
check('main10 SPS no conformance window', false, isset($hevc->getNALByType(33)->unit->conf_win_left_offset));
$out = dumpOf($hevc);
check('main10 dump sub-layer flags', 2, substr_count($out, "(count:2)\n            1, 1\n            0, 1\n"));
check('main10 dump sub_layer[1]', 2, substr_count($out, "        sub_layer[1]:\n            sub_layer_level_idc:60\n"));
check('main10 dump bit depth', true, strpos($out, "    bit_depth_luma_minus8:2 bit_depth_chroma_minus8:2\n") !== false);

/*
 * rext444.hevc: RExt high tier, 4:4:4 separate colour planes, SCC VPS, nuh_layer_id
 */
$hevc = parseHEVC(file_get_contents("$datadir/rext444.hevc"));
check('rext444 parse', true, is_object($hevc));
check('rext444 NAL units', array(
    array(32, 0, 1, 3, 23),
    array(33, 0, 1, 29, 32),
    array(32, 0, 1, 64, 22),
    array(40, 5, 7, 89, 3),
), nalSummary($hevc));
$ptl = $hevc->getNALByType(33)->unit->profile_tier_level;
check('rext444 ptl', array('general_profile_space' => 0, 'general_tier_flag' => 1, 'general_profile_idc' => 4,
                           'general_progressive_source_flag' => 0, 'general_interlaced_source_flag' => 1,
                           'general_non_packed_constraint_flag' => 1, 'general_frame_only_constraint_flag' => 0,
                           'general_level_idc' => 153), ptlFields($ptl, $generalNames));
check('rext444 ptl constraint flags', array(1, 0, 0, 0, 0, 0, 1, 0, 1, 1),
      array($ptl->general_max_12bit_constraint_flag, $ptl->general_max_10bit_constraint_flag,
            $ptl->general_max_8bit_constraint_flag, $ptl->general_max_422chroma_constraint_flag,
            $ptl->general_max_420chroma_constraint_flag, $ptl->general_max_monochrome_constraint_flag,
            $ptl->general_intra_constraint_flag, $ptl->general_one_picture_only_constraint_flag,
            $ptl->general_lower_bit_rate_constraint_flag, $ptl->general_inbld_flag));
check('rext444 ptl no 14bit flag (profile_idc 4)', false, isset($ptl->general_max_14bit_constraint_flag));
$sps = $hevc->getNALByType(33)->unit;
check('rext444 SPS', array(2, 0, 1, 15, 3, 4096, 2160, 1, 4, 4, 12, 1), spsFields($sps));
check('rext444 SPS separate_colour_plane_flag', 1, $sps->separate_colour_plane_flag);
check('rext444 SPS conformance window', array(1, 2, 3, 4),
      array($sps->conf_win_left_offset, $sps->conf_win_right_offset, $sps->conf_win_top_offset, $sps->conf_win_bottom_offset));
// the 2nd VPS (getNALByType returns the first one)
$vps = $hevc->nalList[2]->unit;
check('rext444 SCC VPS id', 3, $vps->vps_video_parameter_set_id);
$ptl = $vps->profile_tier_level;
check('rext444 SCC ptl', array(9, compatFlags(array(9)), 120), array($ptl->general_profile_idc, $ptl->general_profile_compatibility_flag, $ptl->general_level_idc));
check('rext444 SCC ptl constraint flags', array(0, 1, 1, 1, 1, 0, 0, 0, 1, 1, 0),
      array($ptl->general_max_12bit_constraint_flag, $ptl->general_max_10bit_constraint_flag,
            $ptl->general_max_8bit_constraint_flag, $ptl->general_max_422chroma_constraint_flag,
            $ptl->general_max_420chroma_constraint_flag, $ptl->general_max_monochrome_constraint_flag,
            $ptl->general_intra_constraint_flag, $ptl->general_one_picture_only_constraint_flag,
            $ptl->general_lower_bit_rate_constraint_flag, $ptl->general_max_14bit_constraint_flag,
            $ptl->general_inbld_flag));
check('rext444 VPS first', 2, $hevc->getNALByType(32)->unit->vps_video_parameter_set_id);
$out = dumpOf($hevc);
foreach (array("    separate_colour_plane_flag:1\n",
               "        general_max_12bit_constraint_flag:1 general_max_10bit_constraint_flag:0 general_max_8bit_constraint_flag:0\n",
               "        general_max_14bit_constraint_flag:1\n",
               "nal_unit_type:40(SUFFIX_SEI_NUT)\n    nuh_layer_id:5 nuh_temporal_id_plus1:7\n") as $line) {
    check('rext444 dump '.trim(strtok($line, "\n")), true, strpos($out, $line) !== false);
}

/*
 * broken streams
 */
check('bad_vps_reserved.hevc', 'ERROR; vps_reserved_0xffff_16bits:65534', parseHEVC(file_get_contents("$datadir/bad_vps_reserved.hevc")));
// compatibility flag 2 is set: the 43 bits are reserved_zero_7bits, one_picture_only_constraint_flag, reserved_zero_35bits
check('bad_ptl_reserved.hevc', 'ERROR: general_reserved_zero_35bits:1', parseHEVC(file_get_contents("$datadir/bad_ptl_reserved.hevc")));
checkThrows('truncated_sps.hevc throws', function () use ($datadir) {
    $hevc = new IO_HEVC();
    $hevc->parse(file_get_contents("$datadir/truncated_sps.hevc"));
});
$hevc = parseHEVC(file_get_contents("$datadir/no_startcode.hevc"));
check('no_startcode.hevc no NAL units', array(), $hevc->nalList);
check('no_startcode.hevc dump', '', dumpOf($hevc));
$hevc = parseHEVC('');
check('empty input no NAL units', array(), $hevc->nalList);
checkThrows('start code only throws', function () {
    $hevc = new IO_HEVC();
    $hevc->parse("\0\0\1\x40");
});

/*
 * sample/hevcdump.php, sample/hevcnalu.php on the test data
 */
foreach (array('main.hevc', 'main10_sublayers.hevc', 'rext444.hevc') as $file) {
    list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcdump.php', '-f', "$datadir/$file"));
    check("hevcdump $file exit status", 0, $status);
    check("hevcdump $file no warnings", '', $stderr);
    check("hevcdump $file output", 0, strpos($stdout, "header:\n"));
}
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcdump.php', '-f', '-'), file_get_contents("$datadir/main.hevc"));
check('hevcdump stdin exit status', 0, $status);
check('hevcdump stdin output', true, strpos($stdout, "pic_width_in_luma_samples:1920") !== false);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcdump.php', '-f', "$datadir/bad_vps_reserved.hevc"));
check('hevcdump bad_vps_reserved.hevc exit status', 1, $status);
check('hevcdump bad_vps_reserved.hevc message', true, strpos($stdout, "ERROR: hevcdump: ") === 0);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcdump.php'));
check('hevcdump without -f exit status', 1, $status);
check('hevcdump without -f usage', true, strpos($stderr, "Usage: php hevcdump.php") === 0);
foreach (array(34 => "\x44\x01\xc0\x40", 19 => "\x26\x01\xaf\x00\x00\x03\x00\x00\x03\x01\x02\x03\x80") as $type => $expect) {
    list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcnalu.php', '-f', "$datadir/main.hevc", '-t', $type));
    check("hevcnalu -t $type exit status", 0, $status);
    check("hevcnalu -t $type no warnings", '', $stderr);
    check("hevcnalu -t $type raw", bin2hex($expect), bin2hex($stdout));
}

/*
 * -h: hexdump of each NAL unit (start code, NAL header and payload)
 */
$hexHead = "             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef\n";
$hevc = parseHEVC(file_get_contents("$datadir/main.hevc"));
ob_start();
$hevc->dump(array('hexdump' => true));
$out = ob_get_clean();
check('dump -h hexdump count', 7, substr_count($out, $hexHead));
check('dump -h AUD (zero_byte of the 4 byte start code)', true,
      strpos($out, "unit:\n".$hexHead."0x00000000     00 00 00 01 46 01 50 ") !== false);
check('dump -h VPS after the unit lines', true,
      strpos($out, "(count:0)\n".$hexHead."0x00000000                           00 00 00 01 40 01 0c 01 ") !== false);
check('dump -h TRAIL_R', true, strpos($out, "0x00000060                    00 00  00 01 02 02 d0 00 00 03 ") !== false);
check('dump -h without hexdump lines unchanged', dumpOf($hevc), str_replace($hexHead, '', preg_replace('/^0x[0-9a-f]{8} .*\n/m', '', $out)));
check('dump without -h has no hexdump', false, strpos(dumpOf($hevc), $hexHead));
foreach (array('main.hevc', 'main10_sublayers.hevc', 'rext444.hevc') as $file) {
    list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcdump.php', '-f', "$datadir/$file", '-h'));
    list($status2, $plain, $stderr2) = runPHP(array($root.'/sample/hevcdump.php', '-f', "$datadir/$file"));
    $hevc = parseHEVC(file_get_contents("$datadir/$file"));
    check("hevcdump -h $file exit status", 0, $status);
    check("hevcdump -h $file no warnings", '', $stderr);
    check("hevcdump -h $file hexdump count", count($hevc->nalList), substr_count($stdout, $hexHead));
    check("hevcdump $file without -h", dumpOf($hevc), $plain);
}

/*
 * build(): round trip, header edit, exceptions, sample/hevcrebuild.php
 */
foreach (array('main.hevc', 'main10_sublayers.hevc', 'rext444.hevc', 'no_startcode.hevc') as $file) {
    $data = file_get_contents("$datadir/$file");
    check("build round trip $file", bin2hex($data), bin2hex(parseHEVC($data)->build()));
}
// leading bytes, 3 and 4 byte start codes, trailing zero bytes
foreach (array("xx\0\0\0\1\x02\x01\xaa\0\0\0\0\0\1\x26\x01\0\0\3\1", "\0\0\1\x02\x01\x80\0\0\1\x02\x01", '') as $data) {
    check('build round trip '.bin2hex($data), bin2hex($data), bin2hex(parseHEVC($data)->build()));
}
// NAL header from the fields, payload (with emulation prevention bytes) as is
$data = file_get_contents("$datadir/main.hevc");
$hevc = parseHEVC($data);
$nal = $hevc->getNALByType(1);  // TRAIL_R
$nal->header['nal_unit_type'] = 0;  // TRAIL_N
$nal->header['nuh_temporal_id_plus1'] = 3;
$built = $hevc->build();
check('build edited header', bin2hex(substr($data, 0, 106)."\x00\x03".substr($data, 108)), bin2hex($built));
$hevc2 = parseHEVC($built);
check('build edited header reparse', array(0, 3, 106, 8),
      array($hevc2->nalList[6]->header['nal_unit_type'], $hevc2->nalList[6]->header['nuh_temporal_id_plus1'],
            $hevc2->nalList[6]->_offset, $hevc2->nalList[6]->_length));
// parsed SPS fields are not re-encoded
$hevc = parseHEVC($data);
$hevc->getNALByType(33)->unit->pic_width_in_luma_samples = 640;
check('build SPS fields not re-encoded', bin2hex($data), bin2hex($hevc->build()));
$hevc = parseHEVC($data);
$hevc->nalList[0]->header['nal_unit_type'] = 64;
check('build nal_unit_type out of range throws', 'ERROR: build: nal_unit_type:64 out of range',
      checkThrows('build nal_unit_type out of range', function () use ($hevc) { $hevc->build(); })->getMessage());
check('build before parse throws', true, is_object(checkThrows('build before parse', function () {
    $hevc = new IO_HEVC();
    $hevc->build();
})));
foreach (array('main.hevc', 'rext444.hevc') as $file) {
    $data = file_get_contents("$datadir/$file");
    list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcrebuild.php', '-f', "$datadir/$file"));
    check("hevcrebuild $file exit status", 0, $status);
    check("hevcrebuild $file no warnings", '', $stderr);
    check("hevcrebuild $file output", bin2hex($data), bin2hex($stdout));
}
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcrebuild.php', '-f', '-'), file_get_contents("$datadir/main10_sublayers.hevc"));
check('hevcrebuild stdin', array(0, bin2hex(file_get_contents("$datadir/main10_sublayers.hevc"))), array($status, bin2hex($stdout)));
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcrebuild.php', '-f', "$datadir/bad_vps_reserved.hevc"));
check('hevcrebuild bad_vps_reserved.hevc', array(1, '', "ERROR; vps_reserved_0xffff_16bits:65534\n"), array($status, $stdout, $stderr));
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/hevcrebuild.php'));
check('hevcrebuild without -f', array(1, true), array($status, strpos($stderr, "Usage: php hevcrebuild.php") === 0));

check('no warnings in this process', array(), $warnings);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
