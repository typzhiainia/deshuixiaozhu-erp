<?php
namespace App\Services;
use ZipArchive;

class Workbook
{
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

    private static function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1|ENT_DISALLOWED|ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
    }
}
