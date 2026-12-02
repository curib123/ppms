<?php
declare(strict_types=1);
namespace App\Modules\Reporting;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use Mpdf\Mpdf;
use DomainException;

final class NativeExport
{
    public static function bytes(string $format,string $title,array $metadata,array $headings,array $rows): string
    {
        if(count($rows)>10000||count($headings)>100)throw new DomainException('Narrow the export range.');
        if($format==='xlsx'){
            $book=new Spreadsheet();$sheet=$book->getActiveSheet();$sheet->setTitle('Production report');
            $last=Coordinate::stringFromColumnIndex(count($headings));$r=1;
            $sheet->mergeCells("A1:{$last}1");$sheet->setCellValueExplicit('A1',$title,DataType::TYPE_STRING);
            $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true)->setSize(16);
            foreach($metadata as $label=>$value){
                $r++;$sheet->mergeCells("A$r:$last$r");$sheet->setCellValueExplicit("A$r",$label.': '.$value,DataType::TYPE_STRING);
            }
            $r+=2;$headerRow=$r;
            foreach($headings as $i=>$label)$sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i+1).$r,(string)$label,DataType::TYPE_STRING);
            $sheet->getStyle("A$r:$last$r")->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
            $sheet->getStyle("A$r:$last$r")->getFill()->setFillType('solid')->getStartColor()->setARGB('FF9C2332');
            $sheet->getStyle("A$r:$last$r")->getAlignment()->setWrapText(true);
            $sheet->getRowDimension($r)->setRowHeight(40);
            foreach($rows as $row){
                $r++;
                foreach(array_values($row) as $i=>$value){
                    if($value===null)continue;
                    $cell=Coordinate::stringFromColumnIndex($i+1).$r;
                    // Preserve long decimals and identifiers as text. Numeric
                    // aggregates are supplied as numbers only when exact in Excel.
                    if(is_int($value)||is_float($value))$sheet->setCellValueExplicit($cell,$value,DataType::TYPE_NUMERIC);
                    else $sheet->setCellValueExplicit($cell,(string)$value,DataType::TYPE_STRING);
                }
            }
            foreach($headings as $i=>$label)$sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i+1))->setWidth(min(45,max(15,mb_strlen((string)$label)*.65)));
            $sheet->freezePane('B'.($headerRow+1));
            $sheet->getStyle("A$headerRow:$last".max($r,$headerRow))->getAlignment()->setVertical('center');
            $tmp=tempnam(WRITEPATH,'ppm-xlsx-');
            if($tmp===false)throw new \RuntimeException('Cannot allocate export.');
            try{(new Xlsx($book))->save($tmp);$bytes=file_get_contents($tmp);if($bytes===false)throw new \RuntimeException('Export failed.');return $bytes;}
            finally{$book->disconnectWorksheets();@unlink($tmp);}
        }
        if($format==='pdf'){
            $dir=WRITEPATH.'cache/mpdf';if(!is_dir($dir)&&!mkdir($dir,0775,true)&&!is_dir($dir))throw new \RuntimeException('PDF cache unavailable.');
            $pdf=new Mpdf(['format'=>count($headings)>8?'A3-L':'A4-L','tempDir'=>$dir,'margin_left'=>10,'margin_right'=>10,'margin_top'=>12,'margin_bottom'=>12,'default_font_size'=>9]);
            $e=static fn($x)=>htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $html='<style>body{font-family:dejavusans;color:#243040}h1{font-size:17pt;margin-bottom:8px}p{font-size:9pt}table{width:100%;border-collapse:collapse}th{background:#9c2332;color:white;font-size:8pt}td{font-size:8pt}td,th{border:1px solid #bdc5ce;padding:5px;vertical-align:top}</style><h1>'.$e($title).'</h1>';
            foreach($metadata as $label=>$value)$html.='<p><b>'.$e($label).':</b> '.$e($value).'</p>';
            $html.='<table><thead><tr>';foreach($headings as $h)$html.='<th>'.$e($h).'</th>';
            $html.='</tr></thead><tbody>';foreach($rows as $row){$html.='<tr>';foreach($row as $cell)$html.='<td>'.$e($cell??'').'</td>';$html.='</tr>';}
            $html.='</tbody></table>';$pdf->SetFooter('PPMS · {PAGENO} / {nbpg}');$pdf->WriteHTML($html);
            return $pdf->Output('',\Mpdf\Output\Destination::STRING_RETURN);
        }
        throw new DomainException('Unsupported export type.');
    }
}
