<?php

/*
  IO_HEVC class v2.2
  (c) 2017/09/14 yoya@awm.jp
  ref) https://www.itu.int/rec/T-REC-H.265
 */

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
}
require_once dirname(__FILE__).'/HEVC/Bit.php';
require_once dirname(__FILE__).'/HEVC/NAL.php';

class IO_HEVC {
    var $_nalList = null;
    var $nalList = null;
    var $_hevcdata = null;

    function parse($hevcdata, $opts = array()) {
        $bit = new IO_Bit();
        $bit_hevc = new IO_HEVC_Bit();
        $bit->input($hevcdata);
        $bit_hevc->input($hevcdata);
        $this->_hevcdata = $hevcdata;
        $this->nalList = [];
        while ($bit->hasNextData(3)) {
            // start code prefix
            $bit->byteAlign();
            if ($bit->getUIBits(24) !== 0x000001) {
                $bit->incrementOffset(-2, 0);
                continue;
            }
            $nal = new IO_HEVC_NAL();
            list($baseOffset, $dummy) = $bit->getOffset();
            $bit_hevc->setOffset($baseOffset, 0);
            $nal->_offset = $baseOffset;
            // start of the start code (zero_byte of a 4 byte start code included)
            $count = count($this->nalList);
            if ($count > 0) {
                $prev = $this->nalList[$count - 1];
                $nal->_startOffset = $prev->_offset + $prev->_length;
            } else if (($baseOffset >= 4) && ($hevcdata[$baseOffset - 4] === "\0")) {
                $nal->_startOffset = $baseOffset - 4;
            } else {
                $nal->_startOffset = $baseOffset - 3;
            }
            $nal->parse($bit_hevc);
            list($offset, $dummy) = $bit->getOffset();
            $bit->setOffset($offset, 0);
            $bit->byteAlign();
            while ($bit->hasNextData(3) && $bit->getUIBits(24) !== 0x000001) {
                if ($bit->hasNextData(4)) {
                    if ($bit->getUI32BE() !== 0x00000001) {
                        $bit->incrementOffset(-4, 0);
                    } else {
                        $bit->incrementOffset(-1, 0);
                        break;
                    }
                }
                $bit->incrementOffset(-2, 0);
            }
            if ($bit->hasNextData(3)) {
                $bit->incrementOffset(-3, 0);
            } else { // last nalu
                while ($bit->hasNextData(1)) {
                    $bit->incrementOffset(1, 0);
                }
            }
            list($nextOffset, $dummy) = $bit->getOffset();
            $nal->_length = $nextOffset - $baseOffset;
            $this->nalList[] = $nal;
        }
    }

    function getNALByType($type) {
        foreach ($this->nalList as $nal) {
            $header = $nal->header;
            if ($header["nal_unit_type"] === $type) {
                return $nal;
            }
        }
    }

    function getNALRawDataByType($type) {
        foreach ($this->nalList as $nal) {
            $header = $nal->header;
            if ($header["nal_unit_type"] === $type) {
                return substr($this->_hevcdata, $nal->_offset, $nal->_length);
            }
        }
    }

    function dump($opts = array()) {
        $bitio = null;
        if (empty($opts['hexdump']) === false) {
            $bitio = new IO_Bit();
            $bitio->input($this->_hevcdata);
        }
        foreach ($this->nalList as $nal) {
            $nal->dump($opts, $bitio);
        }
    }

    /*
     * Writes the byte stream from nalList. The bytes before the first
     * start code and each start code are written as in the input, the
     * NAL header from the header fields, the rest of each NAL unit
     * (payload with emulation prevention bytes) as the original bytes.
     * Parsed VPS/SPS fields are not re-encoded.
     */
    function build($opts = array()) {
        $data = $this->_hevcdata;
        if (is_null($data)) {
            throw new Exception("ERROR: build: nothing parsed");
        }
        if (count($this->nalList) === 0) {
            return $data;
        }
        $out = substr($data, 0, $this->nalList[0]->_startOffset);
        foreach ($this->nalList as $nal) {
            $out .= $nal->build($data);
        }
        return $out;
    }
}
