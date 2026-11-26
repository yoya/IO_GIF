IO_GIF
======

Japanese version: [README.md](README.md)

This is a library for interpreting, dumping and rebuilding the GIF binary block by block. It requires IO_Bit.
It reads the header, color tables, extension blocks (Graphic Control, Application, Comment, Plain Text, and unknown ones as raw data) and image blocks,
and can write them back to GIF after changing values. It can also print the LZW codes of an image one code at a time (it does not decode pixels).
Not limited in use, free to copy and modify by MIT license.
Please contact me if it doesn't work in your environment or you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_gif
```

# Usage

- gifdump.php (structure dump)

```
% php vendor/yoya/io_gif/sample/gifdump.php
Usage: php gifdump.php -f <gif_file> [-h] [-z]
% php vendor/yoya/io_gif/sample/gifdump.php -f anim.gif
Signature:GIF Version:89a
Screen: Width:2 Height:2
GlobalColorTableFlag:1 ColorResolution:8 SortFlag:0 SizeOfGlobalColorTable: 2
GlobalColorTable:
    #ff0000 #000000 
BlockLabel:0x21 ExtensionLabel:0xFF (Application Extension)
    ApplicationIdentifier:NETSCAPE ApplicationAuthenticationCode:2.0
    ApplicationData.count:1
BlockLabel:0x21 ExtensionLabel:0xF9 (Graphic Control)
    DisposalMethod:0 UserInputFlag:0
    TransparentColorFlag:0 DelayTime:0 TransparentColorIndex:0
BlockLabel:0x21 ExtensionLabel:0xFE (Comment Extension)
    CommentData:hello
BlockLabel:0x2C (Image)
    Left:0 Top:0 Width:2 Height:2
    LocalColorTableFlag:0 InterlaceFlag:0 SortFlag:0 SizeOfLocalColorTable:2
    LZWMinimumCodeSize:2
    SubBlockSizeArray:2 
    LZWcode.len:2
(omit)
BlockLabel:0x3B
```

`-h` adds a hex dump of the bytes of each part, and `-z` adds the decoding steps of the LZW codes of each image block.

```
% php vendor/yoya/io_gif/sample/gifdump.php -f input.gif -z
(omit)
BlockLabel:0x2C (Image)
    Left:0 Top:0 Width:2 Height:2
    LocalColorTableFlag:0 InterlaceFlag:0 SortFlag:0 SizeOfLocalColorTable:2
    LZWMinimumCodeSize:2
    SubBlockSizeArray:2 
    LZWcode.len:2
    CodeBits:2 ClearCode:4 EndCode:5 LZWcodeSize:2 IndicesSize:4
    [0] 4(bits:3) => <clearCode>
    [1] 0(bits:3) => [0] 00
    [2] 6(bits:3) => [1] 00 00
    [3] 1(bits:3) => [3] 01
BlockLabel:0x3B
```

Each line is `[number] code(bits read) => [pixel position] color indices`.

- gifcopy.php (parses, rebuilds and writes the GIF to standard output)

```
% php vendor/yoya/io_gif/sample/gifcopy.php input.gif > output.gif
```

- From PHP

```php
require_once 'IO/GIF.php';

$gif = new IO_GIF();
$gif->parse(file_get_contents('anim.gif'));
echo "{$gif->Screen['Width']}x{$gif->Screen['Height']}\n";  // 2x2
foreach ($gif->BlockList as $idx => $block) {
    if (($block['BlockLabel'] === 0x21) && ($block['ExtensionLabel'] === 0xF9)) {
        $gif->BlockList[$idx]['ExtensionData']['DelayTime'] = 50;  // 0.5 seconds
    }
}
file_put_contents('output.gif', $gif->build());
```

# Design overview

| Class | Role |
|---|---|
| `IO_GIF` | The whole GIF. `parse` / `build` / `dump` of the header and the block list |
| `IO_GIF_LZW` | Dump of the LZW codes of an image block (`dumpLZWCode`) |
| `IO_Bit` (separate package) | Byte- and bit-level reading and writing |

- `parse()` stores the header (`Signature`, `Version`), the logical screen (`Screen`, `GlobalColorTableFlag`, etc.) and `GlobalColorTable` in properties,
  and lists the following blocks up to the Trailer (0x3B) in `BlockList`.
- Each element of `BlockList` has a `BlockLabel` (0x21 extension, 0x2C image, 0x3B trailer).
  - Extension block: `ExtensionLabel` and the interpreted values in `ExtensionData` (Graphic Control: `DisposalMethod`, `DelayTime`, etc.; Application: `ApplicationIdentifier` and the sub-block array `ApplicationData`; Comment: `CommentData` with all sub-blocks concatenated and their lengths in `SubBlockSizeArray`; Plain Text: the header fields (`TextGridLeftPosition`, `CharacterCellWidth`, etc.) and the sub-block array `PlainTextData`; unknown extension: the first block `Data` and the sub-block array `SubBlockData`).
  - Image block: `ImageDescriptor` (position, size, flags), `LocalColorTable`, `LZWMinimumCodeSize`, the concatenated sub-blocks `LZWcode`, and the length of each sub-block `SubBlockSizeArray`.
- `build()` rebuilds the GIF from these values. The color table size fields are calculated from the number of entries, and `LZWcode` is split again by the lengths in `SubBlockSizeArray`. `CommentData` is split by its `SubBlockSizeArray` if the total length is unchanged, otherwise into 255-byte sub-blocks.
  Without edits, `parse()` → `build()` gives the same bytes as the original.
- A color table is an array of `[R, G, B]` arrays.

# Known limitations

- An unknown block label (other than 0x21, 0x2C, 0x3B) makes `parse()` / `build()` throw an `Exception` (gifdump.php and gifcopy.php print the message to standard error and exit with 1).
- `build()` does not pad a color table to a power-of-two number of colors, so pad it yourself if you change the number of colors. The local color table flag is taken from `ImageDescriptor` as is.
- The reserved bits of Graphic Control are written as 0.
- Pixels are not decoded or encoded (only the LZW codes are printed).

# Test

```
% php tests/run.php
```

IO_Bit is loaded from vendor/ (composer install) or include_path.

# Reference

- https://www.w3.org/Graphics/GIF/spec-gif89a.txt
