IO_GIF
======

English version: [README.en.md](README.en.md)

GIF バイナリをブロック単位で解釈・ダンプ・再構築する為のライブラリです。IO_Bit が必要です。
ヘッダ・カラーテーブル・拡張ブロック (Graphic Control, Application, Comment, Plain Text, 未知のものは生データのまま)・画像ブロックを読み、
値を変えて GIF に書き戻せます。画像の LZW 符号を 1 コードずつ表示することもできます (画素のデコードはしません)。
利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。
自分の環境だと動かないとか、機能が欲しいとかいった要望があれば連絡下さい。

# License

MIT License

# Install

```
% composer require yoya/io_gif
```

# Usage

- gifdump.php (構造のダンプ)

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

`-h` で各部分のバイト列の 16 進ダンプを、`-z` で画像ブロックの LZW 符号の解読過程を加えます。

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

`[番号] 符号(読んだビット数) => [画素の位置] カラーインデックス列` の形です。

- gifcopy.php (parse して build し直した GIF を標準出力に出す)

```
% php vendor/yoya/io_gif/sample/gifcopy.php input.gif > output.gif
```

- PHP から使う

```php
require_once 'IO/GIF.php';

$gif = new IO_GIF();
$gif->parse(file_get_contents('anim.gif'));
echo "{$gif->Screen['Width']}x{$gif->Screen['Height']}\n";  // 2x2
foreach ($gif->BlockList as $idx => $block) {
    if (($block['BlockLabel'] === 0x21) && ($block['ExtensionLabel'] === 0xF9)) {
        $gif->BlockList[$idx]['ExtensionData']['DelayTime'] = 50;  // 0.5 秒
    }
}
file_put_contents('output.gif', $gif->build());
```

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_GIF` | GIF 全体。ヘッダとブロック列の `parse` / `build` / `dump` |
| `IO_GIF_LZW` | 画像ブロックの LZW 符号のダンプ (`dumpLZWCode`) |
| `IO_Bit` (別パッケージ) | バイト・ビット単位の読み書き |

- `parse()` は、ヘッダ (`Signature`, `Version`)・論理画面 (`Screen`, `GlobalColorTableFlag` など)・`GlobalColorTable` をプロパティに、
  その後のブロックを Trailer (0x3B) まで `BlockList` に並べる。
- `BlockList` の各要素は `BlockLabel` (0x21 拡張, 0x2C 画像, 0x3B 終端) を持つ。
  - 拡張ブロック: `ExtensionLabel` と、解釈した値の `ExtensionData` (Graphic Control は `DisposalMethod` `DelayTime` など、Application は `ApplicationIdentifier` とサブブロックの配列 `ApplicationData`、Comment は全サブブロックを連結した `CommentData` と各サブブロックの長さ `SubBlockSizeArray`、Plain Text はヘッダの値 (`TextGridLeftPosition` `CharacterCellWidth` など) とサブブロックの配列 `PlainTextData`、未知の拡張は最初のブロック `Data` とサブブロックの配列 `SubBlockData`)。
  - 画像ブロック: `ImageDescriptor` (位置・大きさ・フラグ)、`LocalColorTable`、`LZWMinimumCodeSize`、サブブロックを連結した `LZWcode` と各サブブロックの長さ `SubBlockSizeArray`。
- `build()` はこれらの値から GIF を作り直す。カラーテーブルの大きさのフィールドは配列の要素数から計算し、`LZWcode` は `SubBlockSizeArray` の長さで区切り直す。`CommentData` は、全体の長さが変わっていなければ `SubBlockSizeArray` で、変わっていれば 255 バイトずつに区切る。
  編集していなければ、`parse()` → `build()` で元と同じバイト列になる。
- カラーテーブルは `[R, G, B]` の配列の配列。

# 既知の制限

- 未知のブロックラベル (0x21, 0x2C, 0x3B 以外) があると、`parse()` / `build()` は `Exception` を投げる (gifdump.php と gifcopy.php はメッセージを標準エラーに出し、終了コード 1 で終わる)。
- `build()` はカラーテーブルを 2 のべき乗の色数に揃えないので、色数を変えた場合は自分で揃える必要がある。ローカルカラーテーブルの有無のフラグは `ImageDescriptor` の値をそのまま使う。
- Graphic Control の予約ビットは 0 で書き出す。
- 画素のデコード・エンコードはしない (LZW 符号の表示のみ)。

# Test

```
% php tests/run.php
```

IO_Bit は vendor/ (composer install) か include_path から読み込みます。

# Reference

- https://www.w3.org/Graphics/GIF/spec-gif89a.txt

## IO_Bit の利用箇所

画面の幅と高さは `getUI16LE()` で読みます。LZW コードのダンプでは `getUIBitsLSB()` で下位ビットからコードを取り出します。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
