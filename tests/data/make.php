<?php
/*
 * generator of the synthetic test data (HEVC Annex B byte streams)
 * usage: php tests/data/make.php
 *   writes every file in tests/data/ (byte-identical on each run)
 * ref) ITU-T H.265 (7.3 syntax, Annex B byte stream format)
 *
 * The parameter sets follow the syntax as far as IO_HEVC reads them
 * (VPS up to vps_sub_layer_ordering_info_present_flag, SPS up to
 * sps_sub_layer_ordering_info_present_flag); the rest of each RBSP and the
 * slice data are filler, so the streams are not decodable.
 */

$dir = dirname(__FILE__);

function u($v, $n) { return $n ? sprintf("%0{$n}b", $v) : ''; }
function ue($v) {  // 0-th order Exp-Golomb
    $b = decbin($v + 1);
    return str_repeat('0', strlen($b) - 1).$b;
}
// bit string + rbsp_trailing_bits => bytes
function rbsp($s) {
    $s = str_replace(' ', '', $s).'1';
    $s = str_pad($s, (int)ceil(strlen($s) / 8) * 8, '0');
    $o = '';
    foreach (str_split($s, 8) as $b) {
        $o .= chr(bindec($b));
    }
    return $o;
}
// insert emulation_prevention_three_byte (7.4.2)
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
// nal_unit_header + payload (with emulation prevention)
function nal($type, $rbsp, $layer = 0, $tid1 = 1) {
    $h = (($type << 9) | ($layer << 3) | $tid1);
    return pack('n', $h).epb($rbsp);
}

// general / sub_layer profile part of profile_tier_level (7.3.3)
// $p: space, tier, idc, compat (list of j), flags (progressive, interlaced, non_packed, frame_only),
//     c43: 43 bits after frame_only_constraint_flag, b: inbld_flag or reserved_zero_bit
function ptlProfile($p) {
    $compat = 0;
    foreach ($p['compat'] as $j) {
        $compat |= 1 << (31 - $j);
    }
    return u($p['space'], 2).u($p['tier'], 1).u($p['idc'], 5).u($compat, 32).
        implode('', $p['flags']).$p['c43'].u($p['b'], 1);
}
// profile_tier_level(1, maxNumSubLayersMinus1), $subs: list of [profile or null, level or null]
function ptl($general, $level, $subs = []) {
    $s = ptlProfile($general).u($level, 8);
    foreach ($subs as $sub) {
        $s .= ($sub[0] ? '1' : '0').(is_null($sub[1]) ? '0' : '1');
    }
    if (count($subs) > 0) {
        $s .= str_repeat('00', 8 - count($subs));
    }
    foreach ($subs as $sub) {
        if ($sub[0]) {
            $s .= ptlProfile($sub[0]);
        }
        if (! is_null($sub[1])) {
            $s .= u($sub[1], 8);
        }
    }
    return $s;
}
function vps($id, $maxSubLayersMinus1, $ptl, $reserved = 0xffff) {
    $s = u($id, 4).'1'.'1'.u(0, 6).u($maxSubLayersMinus1, 3).'1'.u($reserved, 16).$ptl;
    $s .= '1';  // vps_sub_layer_ordering_info_present_flag
    for ($i = 0; $i <= $maxSubLayersMinus1; $i++) {
        $s .= ue(4).ue(2).ue(0);  // max_dec_pic_buffering_minus1, num_reorder_pics, max_latency_increase_plus1
    }
    $s .= u(0, 6).ue(0).'0'.'0';  // vps_max_layer_id, vps_num_layer_sets_minus1, timing_info, extension
    return nal(32, rbsp($s));
}
// $c: [vpsId, maxSubLayersMinus1, ptl, spsId, chroma, separate, width, height, confwin (null or 4 offsets),
//      bitDepthLuma-8, bitDepthChroma-8, log2MaxPocLsb-4]
function sps($c) {
    $s = u($c['vps'], 4).u($c['subs'], 3).'1'.$c['ptl'].ue($c['id']).ue($c['chroma']);
    if ($c['chroma'] === 3) {
        $s .= u($c['separate'], 1);
    }
    $s .= ue($c['width']).ue($c['height']);
    if (is_null($c['confwin'])) {
        $s .= '0';
    } else {
        $s .= '1'.implode('', array_map('ue', $c['confwin']));
    }
    $s .= ue($c['luma']).ue($c['chromaDepth']).ue($c['poc']);
    $s .= '1';  // sps_sub_layer_ordering_info_present_flag
    for ($i = 0; $i <= $c['subs']; $i++) {
        $s .= ue(4).ue(2).ue(0);
    }
    $s .= ue(0).ue(2).ue(0).ue(3);  // log2_min_luma_coding_block_size_minus3 ... (filler from here)
    return nal(33, rbsp($s));
}

$sc3 = "\0\0\1";
$sc4 = "\0\0\0\1";
$noFlags = str_repeat('0', 43);
$main = ['space' => 0, 'tier' => 0, 'idc' => 1, 'compat' => [1, 2], 'flags' => [1, 0, 0, 1], 'c43' => $noFlags, 'b' => 0];

$files = [];

/*
 * main.hevc: Main profile 1920x1080 (coded 1920x1088 with a conformance window),
 *   AUD, VPS, SPS, PPS, prefix SEI, IDR slice with emulation prevention bytes, TRAIL_R with temporal id
 *   leading zero_byte before the first start code, 3 and 4 byte start codes
 */
$ptlMain = ptl($main, 123);  // level 4.1
$aud = nal(35, rbsp('010'));                 // pic_type 2
$v = vps(0, 0, $ptlMain);
$s = sps(['vps' => 0, 'subs' => 0, 'ptl' => $ptlMain, 'id' => 0, 'chroma' => 1, 'width' => 1920, 'height' => 1088,
          'confwin' => [0, 0, 0, 4], 'luma' => 0, 'chromaDepth' => 0, 'poc' => 4]);
$p = nal(34, rbsp(ue(0).ue(0).'0000000'));
$sei = nal(39, "\x05\x02\xab\xcd\x80");      // user_data_unregistered-ish filler
$idr = nal(19, "\xaf\x00\x00\x00\x00\x01\x02\x03\x80");  // slice data with 00 00 0x sequences
$trail = nal(1, "\xd0\x00\x00\x02\x80", 0, 2);
$files['main.hevc'] = "\0".$sc4.$aud.$sc4.$v.$sc3.$s.$sc3.$p.$sc4.$sei.$sc3.$idr.$sc4.$trail;

/*
 * main10_sublayers.hevc: Main 10, 3 temporal sub-layers in VPS and SPS
 *   sub-layer 0: profile (Main 10, one_picture_only) and level, sub-layer 1: level only
 */
$main10 = ['space' => 0, 'tier' => 0, 'idc' => 2, 'compat' => [2], 'flags' => [1, 0, 0, 1],
           'c43' => '0000000'.'0'.str_repeat('0', 35), 'b' => 0];
$sub0 = ['space' => 0, 'tier' => 0, 'idc' => 2, 'compat' => [2], 'flags' => [1, 0, 0, 1],
         'c43' => '0000000'.'1'.str_repeat('0', 35), 'b' => 1];
$ptl10 = ptl($main10, 93, [[$sub0, 90], [null, 60]]);
$v = vps(1, 2, $ptl10);
$s = sps(['vps' => 1, 'subs' => 2, 'ptl' => $ptl10, 'id' => 2, 'chroma' => 1, 'width' => 64, 'height' => 64,
          'confwin' => null, 'luma' => 2, 'chromaDepth' => 2, 'poc' => 0]);
$files['main10_sublayers.hevc'] = $sc4.$v.$sc4.$s.$sc4.nal(34, rbsp(ue(0).ue(2).'0000000'));

/*
 * rext444.hevc: RExt (4:4:4 12 bit, high tier), separate_colour_plane_flag, nuh_layer_id
 *   and an SCC VPS (profile_idc 9: max_14bit_constraint_flag)
 */
$rext = ['space' => 0, 'tier' => 1, 'idc' => 4, 'compat' => [4], 'flags' => [0, 1, 1, 0],
         // max_12bit, 10bit, 8bit, 422, 420, mono, intra, one_picture_only, lower_bit_rate, reserved 34
         'c43' => '1 0 0 0 0 0 1 0 1'.str_repeat('0', 34), 'b' => 1];
$scc = ['space' => 0, 'tier' => 0, 'idc' => 9, 'compat' => [9], 'flags' => [1, 0, 0, 1],
        'c43' => '0 1 1 1 1 0 0 0 1'.'1'.str_repeat('0', 33), 'b' => 0];
$ptlRext = ptl($rext, 153);
$v = vps(2, 0, $ptlRext);
$s = sps(['vps' => 2, 'subs' => 0, 'ptl' => $ptlRext, 'id' => 15, 'chroma' => 3, 'separate' => 1,
          'width' => 4096, 'height' => 2160, 'confwin' => [1, 2, 3, 4], 'luma' => 4, 'chromaDepth' => 4, 'poc' => 12]);
$files['rext444.hevc'] = $sc3.$v.$sc3.$s.$sc3.vps(3, 0, ptl($scc, 120)).$sc3.nal(40, "\x80", 5, 7);

/*
 * broken streams
 */
// vps_reserved_0xffff_16bits is not 0xffff
$files['bad_vps_reserved.hevc'] = $sc4.vps(0, 0, $ptlMain, 0xfffe);
// general_reserved_zero_43bits is not 0
$bad = $main;
$bad['c43'] = str_repeat('0', 42).'1';
$files['bad_ptl_reserved.hevc'] = $sc4.vps(0, 0, ptl($bad, 123));
// SPS cut in the middle of profile_tier_level
$s = sps(['vps' => 0, 'subs' => 0, 'ptl' => $ptlMain, 'id' => 0, 'chroma' => 1, 'width' => 1920, 'height' => 1088,
          'confwin' => null, 'luma' => 0, 'chromaDepth' => 0, 'poc' => 4]);
$files['truncated_sps.hevc'] = $sc4.substr($s, 0, 8);
// no start code
$files['no_startcode.hevc'] = "\x00\x00\x02\x40\x01\x0c\x01\xff\xff\x00\x00\x00\x00";

foreach ($files as $name => $data) {
    file_put_contents("$dir/$name", $data);
}
