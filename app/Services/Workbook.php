<?php
namespace App\Services;
use DOMDocument;
use DOMElement;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class Workbook
{
    private const MAX_FILE_BYTES = 5 * 1024 * 1024;
    private const MAX_XML_BYTES = 8 * 1024 * 1024;
    private const MAX_ROWS = 2000;

    public static function make(array $sheets): string
    {
        $path=tempnam(storage_path('app'),'xlsx-');
        $zip=new ZipArchive;
        if ($zip->open($path,ZipArchive::OVERWRITE)!==true) throw new \RuntimeException('无法创建工作簿。');
        $m='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $r='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $p='http://schemas.openxmlformats.org/package/2006/relationships';
        $types='<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        $links=$names='';
        $i=0;
        foreach ($sheets as $name=>$rows) {
            $i++;
            $types.='<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $links.='<Relationship Id="rId'.$i.'" Type="'.$r.'/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
            $names.='<sheet name="'.self::xml($name).'" sheetId="'.$i.'" r:id="rId'.$i.'"/>';
            $sheet='<worksheet xmlns="'.$m.'"><sheetData>';
            foreach ($rows as $n=>$row) {
                $sheet.='<row r="'.($n+1).'">';
                foreach ($row as $v) {
                    $sheet.=is_string($v)?'<c t="inlineStr"><is><t xml:space="preserve">'.self::xml($v).'</t></is></c>':'<c><v>'.$v.'</v></c>';
                }
                $sheet.='</row>';
            }
            $zip->addFromString('xl/worksheets/sheet'.$i.'.xml',$sheet.'</sheetData></worksheet>');
        }
        $zip->addFromString('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'.$types.'</Types>');
        $zip->addFromString('_rels/.rels','<Relationships xmlns="'.$p.'"><Relationship Id="rId1" Type="'.$r.'/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships xmlns="'.$p.'">'.$links.'</Relationships>');
        $zip->addFromString('xl/workbook.xml','<workbook xmlns="'.$m.'" xmlns:r="'.$r.'"><sheets>'.$names.'</sheets></workbook>');
        if (!$zip->close()) throw new \RuntimeException('无法保存工作簿。');
        return $path;
    }

    /** @return list<list<string>> */
    public static function read(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw ValidationException::withMessages(['file' => '无法读取上传文件。']);
        }
        $size = filesize($path);
        if ($size === false || $size > self::MAX_FILE_BYTES) {
            throw ValidationException::withMessages(['file' => '文件大小不能超过 5 MB。']);
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => '无法读取上传文件。']);
        }
        $header = fread($handle, 4);
        fclose($handle);

        return $header === "PK\x03\x04" ? self::readXlsx($path) : self::readCsv($path);
    }

    /** @return list<list<string>> */
    private static function readXlsx(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file' => '工作簿损坏或格式不正确。']);
        }
        try {
            $sharedStrings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $sst = self::loadXmlEntry($zip, 'xl/sharedStrings.xml');
                foreach ($sst->getElementsByTagName('*') as $node) {
                    if ($node->localName !== 'si') continue;
                    $text = '';
                    foreach ($node->getElementsByTagName('*') as $child) {
                        if ($child->localName === 't') {
                            $text .= $child->textContent;
                        }
                    }
                    $sharedStrings[] = $text;
                }
            }

            $sheetPath = self::resolveFirstSheetPath($zip);
            $sheetDoc = self::loadXmlEntry($zip, $sheetPath);
            $rows = [];
            foreach ($sheetDoc->getElementsByTagName('*') as $rowNode) {
                if ($rowNode->localName !== 'row') continue;
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => '单次导入最多支持 '.self::MAX_ROWS.' 行数据。']);
                }
                $row = [];
                $nextCol = 0;
                foreach ($rowNode->childNodes as $cell) {
                    if (!$cell instanceof DOMElement || $cell->localName !== 'c') continue;
                    $ref = $cell->getAttribute('r');
                    if ($ref !== '' && preg_match('/^([A-Z]+)\d+$/i', $ref, $m)) {
                        $col = self::columnIndex(strtoupper($m[1]));
                    } else {
                        $col = $nextCol;
                    }
                    while (count($row) < $col) {
                        $row[] = '';
                    }
                    $row[$col] = self::extractCellValue($cell, $sharedStrings);
                    $nextCol = $col + 1;
                }
                $rows[] = array_values($row);
            }
            return $rows;
        } finally {
            $zip->close();
        }
    }

    private static function loadXmlEntry(ZipArchive $zip, string $entry): DOMDocument
    {
        $stat = $zip->statName($entry);
        if (!$stat || ($stat['size'] ?? 0) > self::MAX_XML_BYTES) {
            throw ValidationException::withMessages(['file' => '工作簿内容异常或过大。']);
        }
        $xml = $zip->getFromName($entry);
        if ($xml === false || stripos($xml, '<!DOCTYPE') !== false) {
            throw ValidationException::withMessages(['file' => '工作簿格式不受支持。']);
        }
        $doc = new DOMDocument();
        if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw ValidationException::withMessages(['file' => '工作簿 XML 解析失败。']);
        }
        return $doc;
    }

    private static function resolveFirstSheetPath(ZipArchive $zip): string
    {
        if ($zip->locateName('xl/workbook.xml') === false) {
            return 'xl/worksheets/sheet1.xml';
        }
        $wb = self::loadXmlEntry($zip, 'xl/workbook.xml');
        $rid = '';
        foreach ($wb->getElementsByTagName('*') as $node) {
            if ($node->localName !== 'sheet') continue;
            foreach ($node->attributes as $attr) {
                if ($attr->localName === 'id') {
                    $rid = $attr->value;
                    break 2;
                }
            }
        }
        if ($rid !== '' && $zip->locateName('xl/_rels/workbook.xml.rels') !== false) {
            $rels = self::loadXmlEntry($zip, 'xl/_rels/workbook.xml.rels');
            foreach ($rels->getElementsByTagName('*') as $rel) {
                if ($rel->localName !== 'Relationship') continue;
                if ($rel->getAttribute('Id') === $rid) {
                    $target = ltrim($rel->getAttribute('Target'), '/');
                    if (!str_starts_with($target, 'xl/')) {
                        $target = 'xl/'.ltrim($target, './');
                    }
                    if ($zip->locateName($target) !== false) {
                        return $target;
                    }
                }
            }
        }
        return 'xl/worksheets/sheet1.xml';
    }

    private static function columnIndex(string $letters): int
    {
        $index = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }
        return $index - 1;
    }

    private static function extractCellValue(DOMElement $cell, array $sharedStrings): string
    {
        $type = $cell->getAttribute('t');
        if ($type === 'inlineStr') {
            $text = '';
            foreach ($cell->getElementsByTagName('*') as $node) {
                if ($node->localName === 't') {
                    $text .= $node->textContent;
                }
            }
            return $text;
        }
        $raw = '';
        foreach ($cell->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'v') {
                $raw = $child->textContent;
                break;
            }
        }
        if ($type === 's') {
            return $sharedStrings[(int) trim($raw)] ?? '';
        }
        if ($type === 'b') {
            return trim($raw) === '1' ? '1' : '0';
        }
        if (($type === '' || $type === 'n') && preg_match('/^-?\d+\.\d{7,}$/', $raw)) {
            return rtrim(rtrim(number_format((float) $raw, 6, '.', ''), '0'), '.');
        }
        return $raw;
    }

    /** @return list<list<string>> */
    private static function readCsv(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw ValidationException::withMessages(['file' => '无法读取上传文件。']);
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        } elseif (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = mb_convert_encoding($raw, 'UTF-8', 'GB18030');
            if (is_string($converted)) {
                $raw = $converted;
            }
        }
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $fp = fopen('php://temp', 'r+b');
        if ($fp === false) {
            throw ValidationException::withMessages(['file' => '无法解析 CSV 文件。']);
        }
        try {
            fwrite($fp, $raw);
            rewind($fp);
            $rows = [];
            while (($row = fgetcsv($fp, 0, ',', '"', '')) !== false) {
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => '单次导入最多支持 '.self::MAX_ROWS.' 行数据。']);
                }
                $rows[] = array_map(fn ($v) => (string) ($v ?? ''), $row);
            }
            return $rows;
        } finally {
            fclose($fp);
        }
    }

    private static function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1|ENT_DISALLOWED|ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
    }
}
