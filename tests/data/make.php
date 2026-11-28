<?php
/*
 * generate synthetic GIF test data (no real images)
 * usage: php tests/data/make.php [outdir]   (default: this directory)
 *   ref) https://www.w3.org/Graphics/GIF/spec-gif89a.txt
 *   image data is LZW-encoded here (variable-length codes, LSB first).
 */

$dir = isset($argv[1]) ? $argv[1] : dirname(__FILE__);

// GIF LZW encoder. $clearAfter: emit an extra Clear code after that many data codes
function lzw($indices, $minCodeSize, $clearAfter = null) {
    $clear = 1 << $minCodeSize;
    $end = $clear + 1;
    $acc = 0;
    $nbits = 0;
    $out = '';
    $emit = function ($code, $width) use (&$acc, &$nbits, &$out) {
        $acc |= $code << $nbits;
        $nbits += $width;
        while ($nbits >= 8) {
            $out .= chr($acc & 0xff);
            $acc >>= 8;
            $nbits -= 8;
        }
    };
    $reset = function () use (&$dict, &$next, &$width, $clear, $end, $minCodeSize) {
        $dict = array();
        for ($i = 0; $i < $clear; $i++) {
            $dict[chr($i)] = $i;
        }
        $next = $end + 1;
        $width = $minCodeSize + 1;
    };
    $reset();
    $emit($clear, $width);
    $w = '';
    $ncodes = 0;
    foreach ($indices as $idx) {
        $k = chr($idx);
        if ($w === '') {
            $w = $k;
            continue;
        }
        if (isset($dict[$w.$k])) {
            $w .= $k;
            continue;
        }
        $emit($dict[$w], $width);
        $ncodes++;
        if ($next >= (1 << $width) && $width < 12) {
            $width++;
        }
        if ($next < 4096) {
            $dict[$w.$k] = $next++;
        }
        if ($ncodes === $clearAfter || $next >= 4096) {
            $emit($clear, $width);
            $reset();
        }
        $w = $k;
    }
    $emit($dict[$w], $width);
    if ($next >= (1 << $width) && $width < 12) {
        $width++;
    }
    $emit($end, $width);
    if ($nbits > 0) {
        $out .= chr($acc & 0xff);
    }
    return $out;
}

// data sub-blocks with the given sizes (default: 255 each) and a terminator
function subblocks($data, $sizes = null) {
    $out = '';
    if ($sizes === null) {
        $sizes = array_map('strlen', str_split($data, 255));
    }
    $offset = 0;
    foreach ($sizes as $size) {
        $out .= chr($size).substr($data, $offset, $size);
        $offset += $size;
    }
    return $out."\0";
}

function colorTable($n, $seed) {
    $t = '';
    for ($i = 0; $i < $n; $i++) {
        $t .= chr(($i * 37 + $seed) & 0xff).chr(($i * 91 + $seed * 3) & 0xff).chr((255 - $i * 13) & 0xff);
    }
    return $t;
}

// Image Descriptor + optional Local Color Table + LZW sub-blocks
function image($left, $top, $w, $h, $packed, $lct, $minCodeSize, $indices, $clearAfter = null) {
    return "\x2C".pack('vvvv', $left, $top, $w, $h).chr($packed).$lct.
        chr($minCodeSize).subblocks(lzw($indices, $minCodeSize, $clearAfter));
}

// Graphic Control Extension
function gce($disposal, $userInput, $transparent, $delay, $tindex) {
    return "\x21\xF9\x04".chr(($disposal << 2) | ($userInput << 1) | $transparent).pack('v', $delay).chr($tindex)."\0";
}

$files = array();

// GIF87a, 4x2, 4-color GCT (ColorResolution 8bit, sorted), background 2, aspect 49
$files['gct87a.gif'] = "GIF87a".pack('vv', 4, 2)."\xF9\x02\x31".colorTable(4, 1).
    image(0, 0, 4, 2, 0x00, '', 2, array(0, 1, 2, 3, 3, 2, 1, 0))."\x3B";

// GIF89a animation 40x40, 8-color GCT, NETSCAPE loop, two frames
$pixels = array();
$x = 12345;
for ($i = 0; $i < 40 * 40; $i++) {
    $x = ($x * 1103515245 + 12345) & 0x7fffffff;
    $pixels []= ($i % 7 < 3) ? 7 : ($x >> 16) & 7;
}
$pixels2 = array();
for ($i = 0; $i < 16 * 8; $i++) {
    $pixels2 []= ($i * 5) % 16;
}
$files['anim.gif'] = "GIF89a".pack('vv', 40, 40)."\xA2\x00\x00".colorTable(8, 2).
    "\x21\xFF\x0BNETSCAPE2.0".subblocks("\x01".pack('v', 0)).
    gce(1, 0, 1, 10, 7).
    image(0, 0, 40, 40, 0x00, '', 3, $pixels, 300).
    gce(2, 1, 0, 500, 0).
    image(8, 4, 16, 8, 0xE3, colorTable(16, 3), 4, $pixels2)."\x3B";

// GIF89a 8x8 without GCT: comments > 255 bytes, Plain Text, Application, unknown extension, LCT image
$comment = '';
for ($i = 0; strlen($comment) < 300; $i++) {
    $comment .= "comment line $i. ";
}
$comment = substr($comment, 0, 300);
$checker = array();
for ($i = 0; $i < 64; $i++) {
    $checker []= (($i >> 3) + $i) & 1;
}
$files['ext.gif'] = "GIF89a".pack('vv', 8, 8)."\x70\x00\x00".
    "\x21\xFE".subblocks($comment).                              // 255 + 45
    "\x21\xFE".subblocks($comment, array(10, 255, 35)).
    "\x21\x01\x0C".pack('vvvv', 1, 2, 64, 16)."\x08\x10\x01\x00".subblocks("Hello, Plain Text", array(7, 10)).
    "\x21\xFF\x0BXMP DataXMP".subblocks("<x:xmpmeta/>", array(4, 8)).
    "\x21\x99\x03abc".subblocks("defgh", array(2, 3)).
    gce(0, 0, 0, 0, 0).
    image(0, 0, 8, 8, 0x80, "\x00\x00\x00\xff\xff\xff", 2, $checker)."\x3B";

// truncated inside the first image's LZW data, and a file without the Trailer
$files['truncated.gif'] = substr($files['anim.gif'], 0, 400);
$files['notrailer.gif'] = substr($files['gct87a.gif'], 0, -1);

foreach ($files as $name => $data) {
    file_put_contents($dir.'/'.$name, $data);
}
