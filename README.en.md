IO_HEVC
=======

This is a library for splitting an HEVC (H.265) byte stream (Annex B format) into NAL units and interpreting them.
It reads the main values of the VPS and SPS (profile and level, picture size, chroma format, bit depth).
IO_HEIF uses it to make hvcC from HEIC.
IO_Bit is required. Not limited in use, free to copy and modify by MIT license.
Please contact me if it doesn't work in your environment or you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_hevc
```

# Usage

- hevcdump.php (dump of each NAL unit; `-f -` reads from standard input)

```
% php vendor/yoya/io_hevc/sample/hevcdump.php -f input.265
header:
    forbidden_zero_bit:0 nal_unit_type:32(VPS_NUT)
    nuh_layer_id:0 nuh_temporal_id_plus1:1
unit:
    vps_video_parameter_set_id:0 vps_base_layer_internal_flag:1
    vps_base_layer_available_flag:1 vps_max_layers_minus1:0
    vps_max_sub_layers_minus1:0 vps_temporal_id_nesting_flag:1
    profile_tier_level: profilePresentFlag:1 maxNumSubLayersMinus1:0
        general_profile_space:0 general_tier_flag:0 general_profile_idc:1
        general_profile_compatibility_flag: 01000000 00000000 00000000 00000000
(omit)
        general_level_idc:93
        sub_layer_profile_present_flag, sub_layer_level_present_flag: (count:0)
header:
    forbidden_zero_bit:0 nal_unit_type:33(SPS_NUT)
    nuh_layer_id:0 nuh_temporal_id_plus1:1
unit:
(omit)
    ps_seq_parameter_set_id:0 chroma_format_idc:1
    pic_width_in_luma_samples:64 pic_height_in_luma_samples:64
    conformance_window_flag:0
    bit_depth_luma_minus8:0 bit_depth_chroma_minus8:0
    log2_max_pic_order_cnt_lsb_minus4:4
    sps_sub_layer_ordering_info_present_flag:1
header:
    forbidden_zero_bit:0 nal_unit_type:34(PPS_NUT)
    nuh_layer_id:0 nuh_temporal_id_plus1:1
unit:
header:
    forbidden_zero_bit:0 nal_unit_type:19(IDR_W_RADL)
    nuh_layer_id:0 nuh_temporal_id_plus1:1
unit:
```

- hevcnalu.php (writes the first NAL unit of the given type, including the NAL header)

```
% php -d error_reporting='E_ALL & ~E_DEPRECATED' vendor/yoya/io_hevc/sample/hevcnalu.php -f input.265 -t 33 > sps.bin
% xxd sps.bin
00000000: 4201 0101 4000 0003 0090 0000 0300 0003  B...@...........
00000010: 005d a020 8105 97                        .]. ...
```

- From PHP

```php
require_once 'IO/HEVC.php';

$hevc = new IO_HEVC();
$hevc->parse(file_get_contents('input.265'));
$sps = $hevc->getNALByType(33);               // SPS_NUT
echo $sps->unit->pic_width_in_luma_samples, "x", $sps->unit->pic_height_in_luma_samples, "\n";
echo "profile_idc:", $sps->unit->profile_tier_level->general_profile_idc, "\n";
echo "level_idc:", $sps->unit->profile_tier_level->general_level_idc, "\n";
$pps = $hevc->getNALRawDataByType(34);        // PPS_NUT (bytes including the NAL header)
echo bin2hex($pps), "\n";
```

```
64x64
profile_idc:1
level_idc:93
4401c172b46240
```

# Design overview

| Class | Role |
|---|---|
| `IO_HEVC` | Entry point. Splits the data into NAL units at start codes (`00 00 01` / `00 00 00 01`) and parses each with `IO_HEVC_NAL`. `getNALByType()`, `getNALRawDataByType()`, `dump()` |
| `IO_HEVC_NAL` | One NAL unit. Holds the header (`header` array: `nal_unit_type`, `nuh_layer_id`, `nuh_temporal_id_plus1`) and the type-specific content (`unit`) |
| `IO_HEVC_NAL_VPS` | VPS, up to profile_tier_level |
| `IO_HEVC_NAL_SPS` | SPS, up to profile_tier_level, picture size, conformance window, bit depth and `log2_max_pic_order_cnt_lsb_minus4` |
| `IO_HEVC_NAL_PPS`, `IO_HEVC_NAL_Unknown` | Content not parsed (PPS and other types) |
| `IO_HEVC_ProfileTierLevel` | profile_tier_level (the file name is `IO/HEVC/ProfleTierLevel.php`) |
| `IO_HEVC_Bit` | Subclass of `IO_Bit`. `getUI8` / `getUIBit` / `getData` skip emulation prevention bytes (the `03` of `00 00 03`). Exp-Golomb `getUIBitsEG()` / `getSIBitsEG()` |
| `IO_Bit` (separate package) | Bit-level reading |

- Parsed values are properties named after the spec's syntax elements (`$nal->unit->pic_width_in_luma_samples` etc.).
- `getNALByType()` / `getNALRawDataByType()` return the first NAL unit of the type, or `null` if there is none.
- `getNALRawDataByType()` returns the original bytes without the start code, including the NAL header and emulation prevention bytes.
- There is no writer (build).

# Known limitations

- Only the first part of the VPS and SPS is parsed. PPS, slices, SEI and others are not parsed.
- If `sps_max_sub_layers_minus1` (`vps_max_sub_layers_minus1` for the VPS) is greater than 0 (temporal sub-layers), a "not implemented yet" exception is thrown.
- SPS with a non-zero `nuh_layer_id` (H.265 Annex F) is not supported.
- The SPS property name `ps_seq_parameter_set_id` is a typo of the spec's `sps_seq_parameter_set_id`, kept for compatibility.
- hevcdump.php accepts `-h` `-t` `-v` `-d` but they have no effect. hevcnalu.php requires `-t` and does not read standard input (`-f -`).
- PHP 8.2 or later prints Deprecated messages for dynamic properties. On the CLI they go to standard output, so add `-d error_reporting='E_ALL & ~E_DEPRECATED'` when writing the output of hevcnalu.php to a file.

# Test

```
% php tests/run.php
```

# Reference

- ITU-T H.265 High efficiency video coding
  - https://www.itu.int/rec/T-REC-H.265
