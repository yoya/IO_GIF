<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());
require_once 'IO/GIF.php';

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

// LZW codes (LSB first) with explicit code widths: array(array(code, bits), ...)
function lzwcodes($codes) {
    $bit = new IO_Bit();
    foreach ($codes as $c) {
        $bit->putUIBitsLSB($c[0], $c[1]);
    }
    return $bit->output();
}

function subblocks($data) {
    $out = '';
    foreach (str_split($data, 255) as $s) {
        $out .= chr(strlen($s)).$s;
    }
    return $out."\0";
}

// 2x2 image, min code size 2: CLEAR 0 0 0 0 END
function image() {
    $lzw = lzwcodes(array(array(4, 3), array(0, 3), array(0, 3), array(0, 3), array(0, 4), array(5, 4)));
    return "\x2C".pack('vvvv', 0, 0, 2, 2)."\0"."\x02".subblocks($lzw);
}

// 2x2 screen, 2-color global color table
function gif($blocks) {
    return "GIF89a".pack('vv', 2, 2)."\x80\0\0"."\0\0\0\xff\xff\xff".$blocks."\x3B";
}

function parseGIF($data) {
    $gif = new IO_GIF();
    $gif->parse($data);
    return $gif;
}

$gce = "\x21\xF9\x04\x00\x0A\x00\x00\x00"; // Graphic Control, DelayTime:10
$app = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00"; // Application, loop

/*
 * build: Trailer is written once
 */
$data = gif($gce.$app.image());
$gif = parseGIF($data);
check('build round trip', bin2hex($data), bin2hex($gif->build()));

/*
 * LZW dump: previous string is reset on ClearCode
 *   min code size 2: CLEAR 1 1 CLEAR 2 6 END => 01 01 02 (02 02)
 */
$lzw = lzwcodes(array(array(4, 3), array(1, 3), array(1, 3), array(4, 3), array(2, 3), array(6, 3), array(5, 3)));
ob_start();
IO_GIF_LZW::dumpLZWCode($lzw, 2, 100);
$out = ob_get_clean();
check('lzw clear: KwKwK after clear', 1, preg_match('/\[5\] 6\(bits:3\) => \[3\] 02 02\n/', $out));
check('lzw clear: end code width', 1, preg_match('/\[6\] 5\(bits:3\) => <endCode>\n/', $out));

/*
 * LZW dump: code width is reset on ClearCode
 *   min code size 2: CLEAR 1 1 1 (width grows to 4) CLEAR(4) 2 END => widths 3
 */
$lzw = lzwcodes(array(array(4, 3), array(1, 3), array(1, 3), array(1, 3), array(4, 4), array(2, 3), array(5, 3)));
ob_start();
IO_GIF_LZW::dumpLZWCode($lzw, 2, 100);
$out = ob_get_clean();
check('lzw clear: width before clear', 1, preg_match('/\[4\] 4\(bits:4\) => <clearCode>\n/', $out));
check('lzw clear: width reset', 1, preg_match('/\[5\] 2\(bits:3\) => \[3\] 02\n/', $out));

/*
 * parse: extension data does not leak into the next extension block
 */
$gif = parseGIF(gif($gce.$app.image()));
check('ext leak: GCE keys', array('Reserved', 'DisposalMethod', 'UserInputFlag', 'TransparentColorFlag', 'DelayTime', 'TransparentColorIndex'), array_keys($gif->BlockList[0]['ExtensionData']));
check('ext leak: Application keys', array('ApplicationIdentifier', 'ApplicationAuthenticationCode', 'ApplicationData'), array_keys($gif->BlockList[1]['ExtensionData']));

/*
 * dump: lzwcode option may be omitted
 */
$errors = array();
set_error_handler(function ($no, $str) use (&$errors) {
    if ($no !== E_DEPRECATED) {
        $errors[] = $str;
    }
    return true;
});
$gif = parseGIF(gif(image()));
ob_start();
$gif->dump(array('hexdump' => false));
$out = ob_get_clean();
restore_error_handler();
check('dump without lzwcode: no warning', array(), $errors);
check('dump without lzwcode: no LZW dump', false, strpos($out, 'ClearCode:'));

/*
 * no dynamic property creation (deprecated since PHP 8.2)
 */
$errors = array();
set_error_handler(function ($no, $str) use (&$errors) {
    $errors[] = $str;
    return true;
});
$gif = parseGIF(gif($gce.$app.image()));
$gif->build();
$lzw = new IO_GIF_LZW();
$lzw->DGifSetupDecompress(2);
restore_error_handler();
check('no dynamic property', array(), $errors);

/*
 * dump: each extension ends with a newline
 */
$com = "\x21\xFE\x05hello\x00"; // Comment
ob_start();
parseGIF(gif($gce.$app.$com.image()))->dump(array());
$out = ob_get_clean();
check('dump GCE newline', 1, preg_match('/TransparentColorIndex:0\nBlockLabel:/', $out));
check('dump Application newline', 1, preg_match('/ApplicationData.count:1\nBlockLabel:/', $out));
check('dump Comment newline', 1, preg_match('/CommentData:hello\nBlockLabel:/', $out));

/*
 * Comment / Plain Text / unknown extensions: all sub-blocks are read and written back
 */
$comment = str_repeat('a', 200).str_repeat('b', 100);
$com2 = "\x21\xFE".chr(200).substr($comment, 0, 200).chr(100).substr($comment, 200)."\x00"; // 2 sub-blocks
$ptx = "\x21\x01\x0C".pack('vvvv', 1, 2, 16, 8)."\x08\x08\x01\x00"."\x05Hello\x06 World\x00"; // Plain Text
$unk = "\x21\x99\x03abc\x02de\x00"; // unknown extension
$data = gif($com2.$ptx.$unk.image());
ob_start();
$gif = parseGIF($data);
$out = ob_get_clean();
check('extensions: parse prints nothing', '', $out);
check('extensions: block count', 5, count($gif->BlockList));
$ext = $gif->BlockList[0]['ExtensionData'];
check('comment: CommentData', $comment, $ext['CommentData']);
check('comment: SubBlockSizeArray', array(200, 100), $ext['SubBlockSizeArray']);
$ext = $gif->BlockList[1]['ExtensionData'];
check('plain text: header', array(1, 2, 16, 8, 8, 8, 1, 0), array($ext['TextGridLeftPosition'], $ext['TextGridTopPosition'], $ext['TextGridWidth'], $ext['TextGridHeight'], $ext['CharacterCellWidth'], $ext['CharacterCellHeight'], $ext['TextForegroundColorIndex'], $ext['TextBackgroundColorIndex']));
check('plain text: PlainTextData', array('Hello', ' World'), $ext['PlainTextData']);
$ext = $gif->BlockList[2]['ExtensionData'];
check('unknown ext: Data', 'abc', $ext['Data']);
check('unknown ext: SubBlockData', array('de'), $ext['SubBlockData']);
check('extensions: build round trip', bin2hex($data), bin2hex($gif->build()));
ob_start();
$gif->dump(array());
$out = ob_get_clean();
check('dump Plain Text', 1, preg_match('/\(Plain Text Extension\)\n.*TextGridWidth:16 .*\n.*CharacterCellWidth:8 .*\n    PlainTextData:Hello World\nBlockLabel:/', $out));
check('dump unknown ext', 1, preg_match('/ExtensionLabel:0x99 \(Unknown Extension\)\n    Data.len:3 SubBlockData.count:1\nBlockLabel:/', $out));
// comment with a changed length is split into 255-byte sub-blocks
$gif->BlockList[0]['ExtensionData']['CommentData'] = str_repeat('c', 400);
check('comment: edited build', bin2hex(gif("\x21\xFE\xFF".str_repeat('c', 255)."\x91".str_repeat('c', 145)."\x00".$ptx.$unk.image())), bin2hex($gif->build()));

/*
 * unknown separator: parse and build throw an Exception (no output, no exit)
 */
$e = null;
ob_start();
try {
    parseGIF(gif(image()."\x41"));
} catch (Exception $e) {
}
$out = ob_get_clean();
check('parse unknown separator: exception', 'Unknown Separator(65) at byte offset 35', $e ? $e->getMessage() : null);
check('parse unknown separator: no output', '', $out);
$gif = parseGIF(gif(image()));
array_unshift($gif->BlockList, array('BlockLabel' => 0x41));
$e = null;
ob_start();
try {
    $gif->build();
} catch (Exception $e) {
}
$out = ob_get_clean();
check('build unknown separator: exception', 'Unknown Separator(65)', $e ? $e->getMessage() : null);
check('build unknown separator: no output', '', $out);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
