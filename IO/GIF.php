<?php

/*
  IO_GIF class - v3.0.0
  (c) 2011/12/30 yoya@awm.jp
 */

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
    require_once dirname(__FILE__).'/GIF/LZW.php';
}

class IO_GIF {
    var $Signature;
    var $Version;
    var $GlobalColorTable = null;
    var $BlockList;
    var $gifdata;
    var $Screen;
    var $GlobalColorTableFlag;
    var $ColorResolution;
    var $SortFlag;
    var $SizeOfGlobalColorTable;
    var $BackgroundColorIndex;
    var $PixelAspectRatio;
    var $header_byte_size;
    var $globalcolortable_byte_offset;
    var $globalcolortable_byte_size;
    
    function parse($gifdata) {
        $bit = new IO_Bit();
        $bit->input($gifdata);
        $this->gifdata = $gifdata; // for hexdump
        // Header
        $this->Signature = $bit->getData(3);
        $this->Version = $bit->getData(3);
        $this->Screen = array();
        // Logical Screen Descriptor
        $this->Screen['Width'] = $bit->getUI16LE();
        $this->Screen['Height'] = $bit->getUI16LE();
        // <Packed Fields>
        $this->GlobalColorTableFlag = $bit->getUIBit();
        $this->ColorResolution = $bit->getUIBits(3);
        $this->SortFlag = $bit->getUIBit();
        $this->SizeOfGlobalColorTable = $bit->getUIBits(3);
        //
        $this->BackgroundColorIndex = $bit->getUI8();
        $this->PixelAspectRatio = $bit->getUI8();

        list($this->header_byte_size, $dummy) = $bit->getOffset();
        $this->globalcolortable_byte_offset = $this->header_byte_size;
        // Global Color Table
        if ($this->GlobalColorTableFlag) {
            $globalColorTable = array();
            $colorTableSize = pow(2, $this->SizeOfGlobalColorTable+1);
            for ($i = 0 ; $i < $colorTableSize ; $i++) {
                $rgb = array();
                $rgb[] = $bit->getUI8();
                $rgb[] = $bit->getUI8();
                $rgb[] = $bit->getUI8();
                $globalColorTable[] = $rgb;
            }
            $this->GlobalColorTable = $globalColorTable;
        }
        list($block_head_byte_offset, $dummy) = $bit->getOffset();
        $this->globalcolortable_byte_size = $block_head_byte_offset - $this->globalcolortable_byte_offset;
        $this->BlockList = array();
        while (true) {
            list($byte_offset, $dummy) = $bit->getOffset();
            $separator = $bit->getUI8();
            $block = array('BlockLabel' => $separator, 'byte_offset' => $byte_offset);
            switch ($separator) {
            case 0x3B: // Trailer (End of GIF Data Stream)
                break;
            case 0x21: // Extension
                $extensionBlock = array();
                $extensionBlockLabel = $bit->getUI8();
                $block['ExtensionLabel'] = $extensionBlockLabel;
                $extensionDataSize = $bit->getUI8();
                $block['ExtensionBlockSize'] = $extensionDataSize;
                if ($extensionDataSize === 0) {
                    break;
                }
                $extensionData = $bit->getData($extensionDataSize);
                $bit_block = new IO_Bit();
                $bit_block->input($extensionData);
                $subBlockData = array();
                while (($subBlockSize = $bit->getUI8()) > 0) {
                    $subBlockData []= $bit->getData($subBlockSize);
                }
                $subblock_label = 'SubBlockData';
                switch ($extensionBlockLabel) {
                case 0xF9: // Graphic Control
                    $extensionBlock['Reserved'] = $bit_block->getUIBits(3);
                    $extensionBlock['DisposalMethod'] = $bit_block->getUIBits(3);
                    $extensionBlock['UserInputFlag'] = $bit_block->getUIBit();
                    $extensionBlock['TransparentColorFlag'] = $bit_block->getUIBit();
                    $extensionBlock['DelayTime'] = $bit_block->getUI16LE();
                    $extensionBlock['TransparentColorIndex'] = $bit_block->getUI8();
                    if (count($subBlockData) === 0) {
                        $subblock_label = null; // Graphic Control has no sub-block
                    }
                    break;
                case 0xFF: // Application Extension
                    $extensionBlock['ApplicationIdentifier'] = $bit_block->getData(8);
                    $extensionBlock['ApplicationAuthenticationCode'] = $bit_block->getData(3);
                    $subblock_label = 'ApplicationData';
                    break;
                case 0xFE: // Comment Extension
                    $extensionBlock['CommentData'] = $extensionData.implode('', $subBlockData);
                    $subBlockSizeArray = array($extensionDataSize);
                    foreach ($subBlockData as $subBlock) {
                        $subBlockSizeArray []= strlen($subBlock);
                    }
                    $extensionBlock['SubBlockSizeArray'] = $subBlockSizeArray;
                    $subblock_label = null;
                    break;
                case 0x01: // Plain Text Extension
                    $extensionBlock['TextGridLeftPosition'] = $bit_block->getUI16LE();
                    $extensionBlock['TextGridTopPosition'] = $bit_block->getUI16LE();
                    $extensionBlock['TextGridWidth'] = $bit_block->getUI16LE();
                    $extensionBlock['TextGridHeight'] = $bit_block->getUI16LE();
                    $extensionBlock['CharacterCellWidth'] = $bit_block->getUI8();
                    $extensionBlock['CharacterCellHeight'] = $bit_block->getUI8();
                    $extensionBlock['TextForegroundColorIndex'] = $bit_block->getUI8();
                    $extensionBlock['TextBackgroundColorIndex'] = $bit_block->getUI8();
                    $subblock_label = 'PlainTextData';
                    break;
                default:
                    $extensionBlock['Data'] = $extensionData;
                    break;
                }
                if (is_null($subblock_label) === false) {
                    $extensionBlock[$subblock_label] = $subBlockData;
                }
                $block['ExtensionData'] = $extensionBlock;
                break;
            case 0x2C: // Image Separator
                $imageDescriptor = array();
                $imageDescriptor['Left'] = $bit->getUI16LE();
                $imageDescriptor['Top'] = $bit->getUI16LE();
                $imageDescriptor['Width'] = $bit->getUI16LE();
                $imageDescriptor['Height'] = $bit->getUI16LE();
                $imageDescriptor['LocalColorTableFlag'] = $bit->getUIBit();
                $imageDescriptor['InterlaceFlag'] = $bit->getUIBit();
                $imageDescriptor['SortFlag'] = $bit->getUIBit();
                $imageDescriptor['Reserved'] = $bit->getUIBits(2);
                $sizeOfLocalColorTable = $bit->getUIBits(3);
                $imageDescriptor['SizeOfLocalColorTable'] = $sizeOfLocalColorTable;
                $block['ImageDescriptor'] = $imageDescriptor;
                if ($imageDescriptor['LocalColorTableFlag']) {
                    $localColorTable = array();
                    $colorTableSize = pow(2, $sizeOfLocalColorTable+1);
                    for ($i = 0 ; $i < $colorTableSize ; $i++) {
                        $rgb = array();
                        $rgb[] = $bit->getUI8();
                        $rgb[] = $bit->getUI8();
                        $rgb[] = $bit->getUI8();
                        $localColorTable[] = $rgb;
                    }
                    $block['LocalColorTable'] = $localColorTable;
                }
                $block['LZWMinimumCodeSize'] = $bit->getUI8();
                $subBlockSizeArray = array();
                $subBlockData = array();
                $LZWcode = '';
                while (($subBlockSize = $bit->getUI8()) > 0) {
                    $subBlockSizeArray []= $subBlockSize;
                    $LZWcode .= $bit->getData($subBlockSize);
                }
                $block['SubBlockSizeArray'] = $subBlockSizeArray;
                $block['LZWcode'] = $LZWcode;
                break;
            default:
                echo "Unknown Separator($separator)\n";
                print_r($bit->getOffset()); echo "\n";
                exit(0);
                break;
            }
            list($byte_offset2, $dummy) = $bit->getOffset();
            $block['byte_size'] = $byte_offset2 - $byte_offset;
            $this->BlockList[] = $block;
            if ($separator === 0x3B) { // Trailer (End of GIF Data Stream)
                break;
            }
        }
    }
    function dumpColorTable($colorTable) {
        foreach ($colorTable as $idx => $rgb) {
            if (($idx % 8) == 0) {
                echo "    ";
            }
            printf("#%02x%02x%02x ", $rgb[0], $rgb[1], $rgb[2]);
            if (($idx % 8) == 7) {
                echo "\n";
            }
        }
        if (($idx % 8) !== 7) {
            echo "\n";
        }
    }
    function dump($opts) {
        if (empty($opts['hexdump']) === false) {
            $bit = new IO_Bit();
            $bit->input($this->gifdata);
        }
        echo "Signature:{$this->Signature} Version:{$this->Version}\n";
        echo "Screen: Width:{$this->Screen['Width']} Height:{$this->Screen['Height']}\n";
        echo "GlobalColorTableFlag:{$this->GlobalColorTableFlag} ";
        echo "ColorResolution:".($this->ColorResolution + 1)." ";
        echo "SortFlag:{$this->SortFlag} ";
        echo "SizeOfGlobalColorTable: ".pow(2, $this->SizeOfGlobalColorTable+1)."\n";
        if (empty($opts['hexdump']) === false) {
            $bit->hexdump(0, $this->header_byte_size);
        }
        if (is_null($this->GlobalColorTable) === false) {
            echo "GlobalColorTable:\n";
            $this->dumpColorTable($this->GlobalColorTable);
            if (empty($opts['hexdump']) === false) {
                $bit->hexdump($this->globalcolortable_byte_offset, $this->globalcolortable_byte_size);
            }
        }
        foreach ($this->BlockList as $block) {
            $blockLabel = $block['BlockLabel'];
            printf("BlockLabel:0x%02X", $blockLabel);
            switch ($blockLabel) {
            case 0x21: // Extension Block
                $extensionLabel = $block['ExtensionLabel'];
                printf(" ExtensionLabel:0x%02X", $extensionLabel);
                $extensionData = $block['ExtensionData'];
                switch ($extensionLabel) {
                case 0xF9: // Graphic Control
                    echo " (Graphic Control)\n";
                    echo "    DisposalMethod:{$extensionData['DisposalMethod']} UserInputFlag:{$extensionData['UserInputFlag']}\n";
                    echo "    TransparentColorFlag:{$extensionData['TransparentColorFlag']} DelayTime:{$extensionData['DelayTime']} TransparentColorIndex:{$extensionData['TransparentColorIndex']}\n";
                    break;
                case 0xFF: // Application Extension
                    echo " (Application Extension)\n";
                    echo "    ApplicationIdentifier:{$extensionData['ApplicationIdentifier']} ApplicationAuthenticationCode:{$extensionData['ApplicationAuthenticationCode']}\n";
                    echo "    ApplicationData.count:".count($extensionData['ApplicationData'])."\n";
                    break;
                case 0xFE: // Comment Extension
                    echo " (Comment Extension)\n";
                    echo "    CommentData:".$extensionData['CommentData']."\n";
                    break;
                case 0x01: // Plain Text Extension
                    echo " (Plain Text Extension)\n";
                    echo "    TextGridLeftPosition:{$extensionData['TextGridLeftPosition']} TextGridTopPosition:{$extensionData['TextGridTopPosition']} TextGridWidth:{$extensionData['TextGridWidth']} TextGridHeight:{$extensionData['TextGridHeight']}\n";
                    echo "    CharacterCellWidth:{$extensionData['CharacterCellWidth']} CharacterCellHeight:{$extensionData['CharacterCellHeight']} TextForegroundColorIndex:{$extensionData['TextForegroundColorIndex']} TextBackgroundColorIndex:{$extensionData['TextBackgroundColorIndex']}\n";
                    echo "    PlainTextData:".implode('', $extensionData['PlainTextData'])."\n";
                    break;
                default:
                    echo " (Unknown Extension)\n";
                    echo "    Data.len:".strlen($extensionData['Data'])." SubBlockData.count:".count($extensionData['SubBlockData'])."\n";
                    break;
                }
                break;
            case 0x2C: // Image Separator
                echo " (Image)\n";
                $desc = $block['ImageDescriptor'];
                echo "    Left:{$desc['Left']} Top:{$desc['Top']} Width:{$desc['Width']} Height:{$desc['Height']}\n";
                echo "    LocalColorTableFlag:{$desc['LocalColorTableFlag']} InterlaceFlag:{$desc['InterlaceFlag']} SortFlag:{$desc['SortFlag']} SizeOfLocalColorTable:".pow(2, $desc['SizeOfLocalColorTable']+1)."\n";
                if ($desc['LocalColorTableFlag']) {
                    $this->dumpColorTable($block['LocalColorTable']);
                }
                $LZWMinCodeSize = $block['LZWMinimumCodeSize'];
                echo "    LZWMinimumCodeSize:$LZWMinCodeSize\n";
                echo "    SubBlockSizeArray:";
                foreach ($block['SubBlockSizeArray'] as $subBlockSize) {
                    echo "$subBlockSize ";
                }
                echo "\n";
                $LZWcode = $block['LZWcode'];
                echo "    LZWcode.len:".strlen($LZWcode)."\n";
                if (! empty($opts['lzwcode'])) {
                    $indicesSize = $desc['Width'] * $desc['Height'];
                    $lzw = new IO_GIF_LZW();
                    $lzw->dumpLZWCode($LZWcode, $LZWMinCodeSize, $indicesSize);
                    // $lzw->dumpLZWCode_Giflib($LZWcode, $LZWMinCodeSize, $indicesSize);
                }
                break;
            }
            if (empty($opts['hexdump']) === false) {
                $bit->hexdump($block['byte_offset'], $block['byte_size']);
            }
        }
    }
    function build() {
        $bit = new IO_Bit();
        if (isset($this->GlobalColorTable) && (($colorTableSize = count($this->GlobalColorTable)) > 0)) {
            if ($colorTableSize > 256) {
                $colorTableSize = 256; // upper limit number of colors
            }
            if ($colorTableSize < 2) {
                $this->SizeOfGlobalColorTable = 0;
            } else {
                $this->SizeOfGlobalColorTable = ceil(log($colorTableSize, 2)) - 1;
            }
            $this->GlobalColorTableFlag = 1;
        } else {
            $this->GlobalColorTableFlag = 0;
            $this->SizeOfGlobalColorTable = 0;
        }
        // Header
        $bit->putData($this->Signature, 3);
        $bit->putData($this->Version, 3);
        // Logical Screen Descriptor
        $bit->putUI16LE($this->Screen['Width']);
        $bit->putUI16LE($this->Screen['Height']);
        // <Packed Fields>
        $bit->putUIBit($this->GlobalColorTableFlag);
        $bit->putUIBits($this->ColorResolution, 3);
        $bit->putUIBit($this->SortFlag);
        $bit->putUIBits($this->SizeOfGlobalColorTable, 3);
        //
        $bit->putUI8($this->BackgroundColorIndex);
        $bit->putUI8($this->PixelAspectRatio);

        // Global Color Table
        if ($this->GlobalColorTableFlag) {
            $globalColorTable = array();
            $colorTableSize = pow(2, $this->SizeOfGlobalColorTable+1);
            foreach ($this->GlobalColorTable as $rgb) {
                $bit->putUI8($rgb[0]);
                $bit->putUI8($rgb[1]);
                $bit->putUI8($rgb[2]);
            }
        }
        foreach ($this->BlockList as $block) {
            $separator = $block['BlockLabel'];
            if ($separator === 0x3B) { // Trailer (End of GIF Data Stream)
                break;
            }
            $bit->putUI8($separator);
            switch ($separator) {
            case 0x21: // Extension
                $extensionBlockLabel = $block['ExtensionLabel'];
                $extensionDataSize = $block['ExtensionBlockSize'];
                $bit->putUI8($extensionBlockLabel);
                $extensionBlock = $block['ExtensionData'];
                $bit_block = new IO_Bit();
                $subBlockData = array();
                if (isset($extensionBlock['SubBlockData'])) {
                    $subBlockData = $extensionBlock['SubBlockData'];
                }
                switch ($extensionBlockLabel) {
                case 0xF9: // Graphic Control
                    $bit_block->putUIBits(0, 3); // Reserved
                    $bit_block->putUIBits($extensionBlock['DisposalMethod'], 3);
                    $bit_block->putUIBit($extensionBlock['UserInputFlag']);
                    $bit_block->putUIBit($extensionBlock['TransparentColorFlag']);
                    $bit_block->putUI16LE($extensionBlock['DelayTime']);
                    $bit_block->putUI8($extensionBlock['TransparentColorIndex']);
                    break;
                case 0xFF: // Application Extension
                    $bit_block->putData($extensionBlock['ApplicationIdentifier'], 8);
                    $bit_block->putData($extensionBlock['ApplicationAuthenticationCode'], 3);
                    $subBlockData = $extensionBlock['ApplicationData'];
                    break;
                case 0xFE: // Comment Extension
                    $commentData = $extensionBlock['CommentData'];
                    $sizes = array();
                    if (isset($extensionBlock['SubBlockSizeArray'])) {
                        $sizes = $extensionBlock['SubBlockSizeArray'];
                    }
                    if (array_sum($sizes) === strlen($commentData)) {
                        $subBlockData = array();
                        $offset = 0;
                        foreach ($sizes as $size) {
                            $subBlockData []= substr($commentData, $offset, $size);
                            $offset += $size;
                        }
                    } else {
                        $subBlockData = str_split($commentData, 255);
                    }
                    $bit_block->putData((string) array_shift($subBlockData));
                    break;
                case 0x01: // Plain Text Extension
                    $bit_block->putUI16LE($extensionBlock['TextGridLeftPosition']);
                    $bit_block->putUI16LE($extensionBlock['TextGridTopPosition']);
                    $bit_block->putUI16LE($extensionBlock['TextGridWidth']);
                    $bit_block->putUI16LE($extensionBlock['TextGridHeight']);
                    $bit_block->putUI8($extensionBlock['CharacterCellWidth']);
                    $bit_block->putUI8($extensionBlock['CharacterCellHeight']);
                    $bit_block->putUI8($extensionBlock['TextForegroundColorIndex']);
                    $bit_block->putUI8($extensionBlock['TextBackgroundColorIndex']);
                    $subBlockData = $extensionBlock['PlainTextData'];
                    break;
                default:
                    $bit_block->putData($extensionBlock['Data']);
                    break;
                }
                $extensionData = $bit_block->output();
                $extensionDataSize = strlen($extensionData);
                $bit->putUI8($extensionDataSize);
                $bit->putData($extensionData, $extensionDataSize);

                foreach ($subBlockData as $subBlock) {
                    $subBlockSize = strlen($subBlock);
                    $bit->putUI8($subBlockSize);
                    $bit->putData($subBlock);
                }
                $bit->putUI8(0); // $extensionBlockTrailer
                break;
            case 0x2C: // Image Separator
                if (isset($block['LocalColorTable']) && (($colorTableSize = count($block['LocalColorTable'])) > 0)) {
                    if ($colorTableSize > 256) {
                        $colorTableSize = 256; // upper limit number of colors
                    }
                    if ($colorTableSize < 2) {
                        $sizeOfLocalColorTable = 0;
                    } else {
                        $sizeOfLocalColorTable = ceil(log($colorTableSize, 2)) - 1;
                    }
                    $imageDescriptor['LocalColorTableFlag'] = 1;
                } else {
                    $imageDescriptor['LocalColorTableFlag'] = 0;
                    $sizeOfLocalColorTable = 0;
                }

                $imageDescriptor = $block['ImageDescriptor'];
                $bit->putUI16LE($imageDescriptor['Left']);
                $bit->putUI16LE($imageDescriptor['Top']);
                $bit->putUI16LE($imageDescriptor['Width']);
                $bit->putUI16LE($imageDescriptor['Height']);
                $bit->putUIBit($imageDescriptor['LocalColorTableFlag']);
                $bit->putUIBit($imageDescriptor['InterlaceFlag']);
                $bit->putUIBit($imageDescriptor['SortFlag']);
                $bit->putUIBits($imageDescriptor['Reserved'], 2);
                $bit->putUIBits($sizeOfLocalColorTable, 3);

                if ($imageDescriptor['LocalColorTableFlag']) {
                    $localColorTable = $block['LocalColorTable'];
                    $colorTableSize = pow(2, $sizeOfLocalColorTable+1);
                    foreach ($localColorTable as $rgb) {
                        $bit->putUI8($rgb[0]);
                        $bit->putUI8($rgb[1]);
                        $bit->putUI8($rgb[2]);
                    }
                }
                $bit->putUI8($block['LZWMinimumCodeSize']);
                $LZWcode = $block['LZWcode'];
                $LZWcodeLen = strlen($LZWcode);
                $LZWcodeOffset = 0;
                foreach ($block['SubBlockSizeArray'] as $subBlockSize) {
                    $subBlockData = substr($LZWcode, $LZWcodeOffset, $subBlockSize);
                    $bit->putUI8(strlen($subBlockData));
                    $bit->putData($subBlockData);
                    $LZWcodeOffset += $subBlockSize;
                    if ($LZWcodeLen <= $LZWcodeOffset) {
                        if ($LZWcodeLen < $LZWcodeOffset) {
                            fprintf(STDERR, "Warning: LZWcodeLen:$LZWcodeLen < LZWcodeOffset:$LZWcodeOffset\n");
                        }
                        break;
                    }
                }
                $bit->putUI8(0); // Sub-block Trailer
                break;
            default:
                fprintf(STDERR, "Warning: Unknown Separator($separator)\n");
                print_r($bit->getOffset()); echo "\n";
                exit(0);
                break;
            }
        }
        $bit->putUI8(0x3B); // Trailer (End of GIF Data Stream)
        return $bit->output();
    }
}
