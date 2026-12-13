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

function checkThrows($name, $func) {
    global $failed, $passed;
    try {
        $func();
    } catch (Exception $e) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name (exception not thrown)".PHP_EOL;
}
// run a php script in a child process (same include_path, E_ALL), killed after $timeout seconds
function runPHP($args, $cwd = null, $timeout = 10) {
    $cmd = escapeshellarg(PHP_BINARY).' -d include_path='.escapeshellarg(get_include_path()).
         ' -d error_reporting=-1 -d display_errors=stderr '.join(' ', array_map('escapeshellarg', $args));
    $proc = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $cwd);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $deadline = microtime(true) + $timeout;
    while (true) {
        $out .= stream_get_contents($pipes[1]);
        $err .= stream_get_contents($pipes[2]);
        $st = proc_get_status($proc);
        if (! $st['running']) {
            break;
        }
        if (microtime(true) > $deadline) {
            proc_terminate($proc, 9);
            $err .= 'TIMEOUT';
            break;
        }
        usleep(10000);
    }
    $out .= stream_get_contents($pipes[1]);
    $err .= stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    return array($st['running'] ? -1 : $st['exitcode'], $out, $err);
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

/*
 * test data (tests/data/make.php)
 */
$dataDir = $root.'/tests/data';
function dataFile($name) {
    global $dataDir;
    return file_get_contents($dataDir.'/'.$name);
}
// call $func and collect PHP warnings / notices it raises (output is discarded)
function errorsOf($func) {
    $errors = array();
    set_error_handler(function ($no, $str) use (&$errors) { $errors []= $str; return true; });
    ob_start();
    try {
        $func();
    } finally {
        ob_end_clean();
        restore_error_handler();
    }
    return $errors;
}
// decode the LZW data of an image block through IO_GIF_LZW::dumpLZWCode output
function lzwDecode($block) {
    ob_start();
    IO_GIF_LZW::dumpLZWCode($block['LZWcode'], $block['LZWMinimumCodeSize'],
                            $block['ImageDescriptor']['Width'] * $block['ImageDescriptor']['Height']);
    $out = ob_get_clean();
    preg_match_all('/^    \[\d+\] [0-9A-F]+\(bits:\d+\) => \[\d+\]((?: [0-9A-F]{2})+)$/m', $out, $m);
    $indices = array();
    foreach ($m[1] as $s) {
        foreach (explode(' ', trim($s)) as $h) {
            $indices []= hexdec($h);
        }
    }
    return array($indices, substr_count($out, '<clearCode>'));
}
function colorBytes($table) {
    $s = '';
    foreach ($table as $rgb) {
        $s .= chr($rgb[0]).chr($rgb[1]).chr($rgb[2]);
    }
    return $s;
}
function labels($gif) {
    return array_map(function ($b) {
        return sprintf('%02X', $b['BlockLabel']).(isset($b['ExtensionLabel']) ? sprintf(':%02X', $b['ExtensionLabel']) : '');
    }, $gif->BlockList);
}

// make.php regenerates the committed files byte-identically
$tmpDir = sys_get_temp_dir().'/io_gif_test_'.getmypid();
mkdir($tmpDir);
list($status, $out, $err) = runPHP(array($dataDir.'/make.php', $tmpDir));
check('make.php status', array(0, ''), array($status, $err));
foreach (array('gct87a.gif', 'anim.gif', 'ext.gif', 'truncated.gif', 'notrailer.gif') as $name) {
    check("make.php $name", md5(dataFile($name)), md5((string) @file_get_contents("$tmpDir/$name")));
    @unlink("$tmpDir/$name");
}
rmdir($tmpDir);

// gct87a.gif: GIF87a, 4-color GCT, ColorResolution 8bit, sorted
$data = dataFile('gct87a.gif');
$gif = parseGIF($data);
check('gct87a header', array('GIF', '87a', array('Width' => 4, 'Height' => 2)), array($gif->Signature, $gif->Version, $gif->Screen));
check('gct87a packed', array(1, 7, 1, 1, 2, 49),
      array($gif->GlobalColorTableFlag, $gif->ColorResolution, $gif->SortFlag, $gif->SizeOfGlobalColorTable,
            $gif->BackgroundColorIndex, $gif->PixelAspectRatio));
check('gct87a GCT', array(4, substr($data, 13, 12)), array(count($gif->GlobalColorTable), colorBytes($gif->GlobalColorTable)));
check('gct87a offsets', array(13, 13, 12), array($gif->header_byte_size, $gif->globalcolortable_byte_offset, $gif->globalcolortable_byte_size));
check('gct87a blocks', array('2C', '3B'), labels($gif));
$img = $gif->BlockList[0];
check('gct87a image', array('Left' => 0, 'Top' => 0, 'Width' => 4, 'Height' => 2, 'LocalColorTableFlag' => 0,
                            'InterlaceFlag' => 0, 'SortFlag' => 0, 'Reserved' => 0, 'SizeOfLocalColorTable' => 0),
      $img['ImageDescriptor']);
check('gct87a image offset/size', array(25, 2, 18), array($img['byte_offset'], $img['LZWMinimumCodeSize'], $img['byte_size']));
check('gct87a LZW', array(array(0, 1, 2, 3, 3, 2, 1, 0), 1), lzwDecode($img));
check('gct87a trailer', array('BlockLabel' => 0x3B, 'byte_offset' => 43, 'byte_size' => 1), $gif->BlockList[1]);

// anim.gif: NETSCAPE loop, 2 x (GCE + image), LZW > 255 bytes with a Clear code mid-stream, interlaced LCT frame
$data = dataFile('anim.gif');
$gif = parseGIF($data);
check('anim packed', array(1, 2, 0, 2, 8), array($gif->GlobalColorTableFlag, $gif->ColorResolution, $gif->SortFlag,
                                              $gif->SizeOfGlobalColorTable, count($gif->GlobalColorTable)));
check('anim blocks', array('21:FF', '21:F9', '2C', '21:F9', '2C', '3B'), labels($gif));
check('anim NETSCAPE', array('ApplicationIdentifier' => 'NETSCAPE', 'ApplicationAuthenticationCode' => '2.0',
                             'ApplicationData' => array("\x01\x00\x00")), $gif->BlockList[0]['ExtensionData']);
check('anim GCE 1', array('Reserved' => 0, 'DisposalMethod' => 1, 'UserInputFlag' => 0, 'TransparentColorFlag' => 1,
                          'DelayTime' => 10, 'TransparentColorIndex' => 7), $gif->BlockList[1]['ExtensionData']);
check('anim GCE 2', array('Reserved' => 0, 'DisposalMethod' => 2, 'UserInputFlag' => 1, 'TransparentColorFlag' => 0,
                          'DelayTime' => 500, 'TransparentColorIndex' => 0), $gif->BlockList[3]['ExtensionData']);
$pixels = array();
$x = 12345;
for ($i = 0; $i < 40 * 40; $i++) {
    $x = ($x * 1103515245 + 12345) & 0x7fffffff;
    $pixels []= ($i % 7 < 3) ? 7 : ($x >> 16) & 7;
}
$img = $gif->BlockList[2];
$sizes = $img['SubBlockSizeArray'];
check('anim image 1 sub-blocks', array(true, 255, 255, strlen($img['LZWcode'])),
      array(count($sizes) >= 3, $sizes[0], $sizes[1], array_sum($sizes)));
check('anim image 1 LZW (2 clear codes)', array($pixels, 2), lzwDecode($img));
$img = $gif->BlockList[4];
check('anim image 2', array('Left' => 8, 'Top' => 4, 'Width' => 16, 'Height' => 8, 'LocalColorTableFlag' => 1,
                            'InterlaceFlag' => 1, 'SortFlag' => 1, 'Reserved' => 0, 'SizeOfLocalColorTable' => 3),
      $img['ImageDescriptor']);
check('anim image 2 LCT', 16, count($img['LocalColorTable']));
check('anim image 2 LCT bytes', substr($data, $img['byte_offset'] + 10, 48), colorBytes($img['LocalColorTable']));
$pixels2 = array();
for ($i = 0; $i < 16 * 8; $i++) {
    $pixels2 []= ($i * 5) % 16;
}
check('anim image 2 LZW', array($pixels2, 1), lzwDecode($img));

// ext.gif: no GCT, comments > 255 bytes, Plain Text, Application, unknown extension
$gif = parseGIF(dataFile('ext.gif'));
check('ext packed', array(0, 7, 0, 0, null), array($gif->GlobalColorTableFlag, $gif->ColorResolution, $gif->SortFlag,
                                                 $gif->SizeOfGlobalColorTable, $gif->GlobalColorTable));
check('ext blocks', array('21:FE', '21:FE', '21:01', '21:FF', '21:99', '21:F9', '2C', '3B'), labels($gif));
$comment = '';
for ($i = 0; strlen($comment) < 300; $i++) {
    $comment .= "comment line $i. ";
}
$comment = substr($comment, 0, 300);
check('ext comment 1', array('CommentData' => $comment, 'SubBlockSizeArray' => array(255, 45)), $gif->BlockList[0]['ExtensionData']);
check('ext comment 2', array('CommentData' => $comment, 'SubBlockSizeArray' => array(10, 255, 35)), $gif->BlockList[1]['ExtensionData']);
check('ext plain text', array('TextGridLeftPosition' => 1, 'TextGridTopPosition' => 2, 'TextGridWidth' => 64, 'TextGridHeight' => 16,
                              'CharacterCellWidth' => 8, 'CharacterCellHeight' => 16,
                              'TextForegroundColorIndex' => 1, 'TextBackgroundColorIndex' => 0,
                              'PlainTextData' => array('Hello, ', 'Plain Text')), $gif->BlockList[2]['ExtensionData']);
check('ext plain text block size', 12, $gif->BlockList[2]['ExtensionBlockSize']);
check('ext application', array('ApplicationIdentifier' => 'XMP Data', 'ApplicationAuthenticationCode' => 'XMP',
                               'ApplicationData' => array('<x:x', 'mpmeta/>')), $gif->BlockList[3]['ExtensionData']);
check('ext unknown', array('Data' => 'abc', 'SubBlockData' => array('de', 'fgh')), $gif->BlockList[4]['ExtensionData']);
check('ext GCE', array(0, 0, 0, 0, 0), array_values(array_slice($gif->BlockList[5]['ExtensionData'], 1)));
$img = $gif->BlockList[6];
check('ext image LCT', array(1, 0, array(array(0, 0, 0), array(255, 255, 255))),
      array($img['ImageDescriptor']['LocalColorTableFlag'], $img['ImageDescriptor']['SizeOfLocalColorTable'], $img['LocalColorTable']));
$checker = array();
for ($i = 0; $i < 64; $i++) {
    $checker []= (($i >> 3) + $i) & 1;
}
check('ext image LZW', array($checker, 1), lzwDecode($img));

// build round trips
foreach (array('gct87a.gif', 'anim.gif', 'ext.gif') as $name) {
    check("build $name", bin2hex(dataFile($name)), bin2hex(parseGIF(dataFile($name))->build()));
}

// edits through the public properties
$gif = parseGIF(dataFile('gct87a.gif'));
$gif->GlobalColorTable = array_fill(0, 8, array(1, 2, 3));
$out = parseGIF($gif->build());
check('edit GCT 8 colors', array(1, 2, 8), array($out->GlobalColorTableFlag, $out->SizeOfGlobalColorTable, count($out->GlobalColorTable)));
$gif->GlobalColorTable = array_fill(0, 256, array(9, 9, 9));
$out = parseGIF($gif->build());
check('edit GCT 256 colors', array(1, 7, 256), array($out->GlobalColorTableFlag, $out->SizeOfGlobalColorTable, count($out->GlobalColorTable)));
$gif->GlobalColorTable = null;
$built = $gif->build();
$out = parseGIF($built);
check('edit GCT removed', array(0, null, "GIF87a\x04\x00\x02\x00\x78\x02\x31\x2C"), array($out->GlobalColorTableFlag, $out->GlobalColorTable, substr($built, 0, 14)));
$gif = parseGIF(dataFile('anim.gif'));
$gif->BlockList[1]['ExtensionData']['DelayTime'] = 0x1234;
$gif->BlockList[1]['ExtensionData']['DisposalMethod'] = 3;
$gif->BlockList[0]['ExtensionData']['ApplicationData'] = array("\x01\x05\x00");
$gif->BlockList[4]['LocalColorTable'] = array_slice($gif->BlockList[4]['LocalColorTable'], 0, 4);
$out = parseGIF($gif->build());
check('edit GCE', array(3, 0x1234), array($out->BlockList[1]['ExtensionData']['DisposalMethod'], $out->BlockList[1]['ExtensionData']['DelayTime']));
check('edit loop count', array("\x01\x05\x00"), $out->BlockList[0]['ExtensionData']['ApplicationData']);
check('edit LCT 4 colors', array(1, 4), array($out->BlockList[4]['ImageDescriptor']['SizeOfLocalColorTable'], count($out->BlockList[4]['LocalColorTable'])));
check('edit keeps LZW', array($pixels2, 1), lzwDecode($out->BlockList[4]));
$gif = parseGIF(dataFile('anim.gif'));
array_splice($gif->BlockList, 3, 2);  // drop the second frame
$out = parseGIF($gif->build());
check('edit drop frame', array('21:FF', '21:F9', '2C', '3B'), labels($out));
check('edit drop frame LZW', array($pixels, 2), lzwDecode($out->BlockList[2]));
$gif = parseGIF(dataFile('ext.gif'));
$gif->BlockList[2]['ExtensionData']['PlainTextData'] = array('Bye');
$gif->BlockList[4]['ExtensionData']['SubBlockData'] = array();
$out = parseGIF($gif->build());
check('edit plain text', array('Bye'), $out->BlockList[2]['ExtensionData']['PlainTextData']);
check('edit unknown ext', array('Data' => 'abc', 'SubBlockData' => array()), $out->BlockList[4]['ExtensionData']);

// dump(): no warnings, with hexdump and LZW code dump
foreach (array('gct87a.gif', 'anim.gif', 'ext.gif') as $name) {
    $gif = parseGIF(dataFile($name));
    check("dump $name", array(), errorsOf(function () use ($gif) { $gif->dump(array()); }));
    check("dump hexdump lzwcode $name", array(), errorsOf(function () use ($gif) { $gif->dump(array('hexdump' => true, 'lzwcode' => true)); }));
}
ob_start();
parseGIF(dataFile('gct87a.gif'))->dump(array());
$out = ob_get_clean();
check('dump gct87a header', 1, preg_match('/^Signature:GIF Version:87a\nScreen: Width:4 Height:2\nGlobalColorTableFlag:1 ColorResolution:8 SortFlag:1 SizeOfGlobalColorTable: 4\nGlobalColorTable:\n    (#[0-9a-f]{6} ){4}\nBlockLabel:0x2C \(Image\)\n/', $out));
ob_start();
parseGIF(dataFile('anim.gif'))->dump(array());
$out = ob_get_clean();
check('dump anim GCE', 1, preg_match('/    DisposalMethod:2 UserInputFlag:1\n    TransparentColorFlag:0 DelayTime:500 TransparentColorIndex:0\n/', $out));
check('dump anim LCT', 1, preg_match('/LocalColorTableFlag:1 InterlaceFlag:1 SortFlag:1 SizeOfLocalColorTable:16\n    (#[0-9a-f]{6} ){8}\n    (#[0-9a-f]{6} ){8}\n    LZWMinimumCodeSize:4\n/', $out));
check('dump anim app', 1, preg_match('/ApplicationIdentifier:NETSCAPE ApplicationAuthenticationCode:2.0\n    ApplicationData.count:1\n/', $out));
ob_start();
parseGIF(dataFile('ext.gif'))->dump(array());
$out = ob_get_clean();
check('dump ext comment', true, strpos($out, "(Comment Extension)\n    CommentData:$comment\n") !== false);
check('dump ext plain text', true, strpos($out, "    PlainTextData:Hello, Plain Text\n") !== false);

// broken input
checkThrows('parse empty', function () { parseGIF(''); });
checkThrows('parse header only', function () { parseGIF(substr(dataFile('gct87a.gif'), 0, 13)); });
checkThrows('parse truncated GCT', function () { parseGIF(substr(dataFile('gct87a.gif'), 0, 20)); });
checkThrows('parse truncated LZW', function () { parseGIF(dataFile('truncated.gif')); });
checkThrows('parse no trailer', function () { parseGIF(dataFile('notrailer.gif')); });
checkThrows('parse truncated image descriptor', function () { parseGIF(substr(dataFile('gct87a.gif'), 0, 30)); });
checkThrows('parse truncated extension', function () { parseGIF(substr(dataFile('ext.gif'), 0, 100)); });
checkThrows('parse missing sub-block terminator', function () { parseGIF(substr(dataFile('ext.gif'), 0, 13 + 2 + 256 + 46)); });

// sample/gifdump.php, sample/gifcopy.php
foreach (array('gct87a.gif', 'anim.gif', 'ext.gif') as $name) {
    $f = "$dataDir/$name";
    list($status, $out, $err) = runPHP(array($root.'/sample/gifdump.php', '-f', $f));
    check("gifdump $name", array(0, '', 1), array($status, $err, preg_match('/^Signature:GIF Version:8[79]a\n/', $out)));
    list($status, $out, $err) = runPHP(array($root.'/sample/gifdump.php', '-h', '-z', '-f', $f));
    check("gifdump -h -z $name", array(0, '', 1), array($status, $err, preg_match('/CodeBits:\d+ ClearCode:/', $out)));
    list($status, $out, $err) = runPHP(array($root.'/sample/gifcopy.php', $f));
    check("gifcopy $name", array(0, '', md5(dataFile($name))), array($status, $err, md5($out)));
}
foreach (array('truncated.gif', 'notrailer.gif') as $name) {
    list($status, $out, $err) = runPHP(array($root.'/sample/gifdump.php', '-f', "$dataDir/$name"));
    check("gifdump $name fails", array(1, '', 1), array($status, $out, preg_match('/^get\w+: \d+ < \d+ \+ \d+\n$/', $err)));
    list($status, $out, $err) = runPHP(array($root.'/sample/gifcopy.php', "$dataDir/$name"));
    check("gifcopy $name fails", array(1, ''), array($status, $out));
}
list($status, $out, $err) = runPHP(array($root.'/sample/gifdump.php'));
check('gifdump usage', array(1, 1), array($status, preg_match('/^Usage:/', $out)));
list($status, $out, $err) = runPHP(array($root.'/sample/gifcopy.php'));
check('gifcopy usage', array(1, 1), array($status, preg_match('/^Usage:/', $out)));

$gif = new IO_GIF();
$gif->parse(file_get_contents(__DIR__.'/data/anim.gif'));
$second = file_get_contents(__DIR__.'/data/ext.gif');
$gif->parse($second);
check('parse without a global palette clears the previous palette', null, $gif->GlobalColorTable);
check('parse twice: no extra palette', $second, $gif->build());

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
