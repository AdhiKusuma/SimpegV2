<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/** Adds local Excel lookups to the existing import workbook; no database writes. */
class PayrollImportTemplateService
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PKG = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const TEXT_COLUMNS = ['B', 'D', 'E', 'F', 'G', 'H', 'I', 'AH', 'AI'];

    public function create(array $employees, int $year, int $month, PayrollWorkbookService $workbooks): string
    {
        $path = $workbooks->template();
        $zip = new ZipArchive;
        $streams = [];
        $scratch = [];
        try {
            if ($zip->open($path) !== true) {
                throw new RuntimeException('Template payroll tidak dapat dibuka.');
            }
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $relations = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $types = $this->xml($zip, '[Content_Types].xml');
            $styles = $this->xml($zip, 'xl/styles.xml');
            $accountStyle = $this->accountStyle($styles);
            $sheets = $workbook->getElementsByTagNameNS(self::NS, 'sheets')->item(0);
            $sourcePath = null;
            $examplePath = null;
            foreach ($sheets->childNodes as $sheet) {
                if ($sheet instanceof DOMElement && in_array($sheet->getAttribute('name'), ['Template Import', 'Contoh Pengisian'], true)) {
                    $relId = $sheet->getAttributeNS(self::REL, 'id');
                    foreach ($relations->documentElement->childNodes as $relation) {
                        if ($relation instanceof DOMElement && $relation->getAttribute('Id') === $relId) {
                            $target = $relation->getAttribute('Target');
                            $part = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                            if ($sheet->getAttribute('name') === 'Template Import') {
                                $sourcePath = $part;
                            } else {
                                $examplePath = $part;
                            }
                        }
                    }
                }
            }
            if ($sourcePath === null || $examplePath === null) {
                throw new RuntimeException('Sheet template atau contoh payroll tidak tersedia.');
            }
            $template = $this->xml($zip, $sourcePath);
            $xp = $this->xpath($template);
            $data = $xp->query('/m:worksheet/m:sheetData')->item(0);
            $styleRow = $xp->query('m:row[@r="3"]', $data)->item(0);
            $styleRow = $styleRow ? clone $styleRow : null;
            $this->clearRows($template);
            $ref = clone $template;
            $templateRows = $this->rowStream();
            $streams[] = $templateRows;
            $referenceRows = $this->rowStream();
            $streams[] = $referenceRows;
            $refXp = $this->xpath($ref);
            $refData = $refXp->query('/m:worksheet/m:sheetData')->item(0);
            $this->text($this->cell($ref, $refData, 1, 'A'), 'REFERENSI PEGAWAI');
            $this->text($this->cell($ref, $refData, 2, 'A'), 'ID Lookup');
            $this->text($this->cell($ref, $refData, 1, 'AL'), 'Tanggal gajian (ubah sesuai periode)');
            $date = sprintf('25-%02d-%04d', $month, $year);
            $this->text($this->cell($ref, $refData, 2, 'AL'), $date);
            $referenceNotes = [
                4 => 'Identitas: data pegawai dan jabatan aktif. Nominal: master payroll tersimpan. Rekening diisi manual.',
                5 => 'Nominal kosong berarti master payroll belum tersedia. Isi sebelum import.',
                6 => 'Edit nominal bulanan di Template Import, simpan Excel, lalu unggah sesuai periode.',
                7 => 'Masa kerja tidak diisi otomatis. Jumlah keluarga mengikuti data keluarga, bukan dasar perhitungan tunjangan.',
            ];
            $numeric = array_merge(range(9, 12), range(13, 24), range(26, 30));
            foreach ($employees as $index => $employee) {
                $rowNumber = $index + 3;
                $row = $this->row($ref, $refData, $rowNumber, $styleRow);
                foreach ($employee as $col => $value) {
                    $cell = $this->cell($ref, $refData, $rowNumber, $this->column($col + 1));
                    if ($value !== null && in_array($col, $numeric, true)) {
                        $cell->setAttribute('t', 'n');
                        $cell->appendChild($ref->createElementNS(self::NS, 'v', (string) $value));
                    } else {
                        $this->text($cell, (string) ($value ?? ''));
                    }
                }
                if (isset($referenceNotes[$rowNumber])) {
                    $this->text($this->cell($ref, $refData, $rowNumber, 'AL'), $referenceNotes[$rowNumber]);
                }
                $this->writeRow($ref, $row, $referenceRows);
            }
            foreach ($referenceNotes as $number => $note) {
                if ($number > count($employees) + 2) {
                    $cell = $this->cell($ref, $refData, $number, 'AL');
                    $this->text($cell, $note);
                    $this->writeRow($ref, $cell->parentNode, $referenceRows);
                }
            }
            $lastReference = max(3, count($employees) + 2);
            $lastInput = max(502, count($employees) + 102);
            $lookup = "'Referensi Pegawai'!\$A\$3:\$AJ\$$lastReference";
            $exampleRow = null;
            for ($rowNumber = 3; $rowNumber <= $lastInput; $rowNumber++) {
                $row = $this->row($template, $data, $rowNumber, $styleRow);
                for ($col = 1; $col <= 36; $col++) {
                    $column = $this->column($col);
                    $cell = $this->cell($template, $data, $rowNumber, $column);
                    if (in_array($column, ['C', 'E', 'AH'], true)) {
                        $this->text($cell, '');
                        if ($column !== 'C') { $cell->setAttribute('s', (string) $accountStyle); }
                        continue;
                    }
                    $lookupValue = 'VLOOKUP($C'.$rowNumber.','.$lookup.','.$col.',FALSE)';
                    // INDEX retains text identifiers (including leading zeros)
                    // across Excel-compatible calculation engines.
                    $isText = in_array($column, self::TEXT_COLUMNS, true);
                    if ($isText) {
                        $lookupValue = "INDEX('Referensi Pegawai'!\$".$column.'$3:$'.$column.'$'.$lastReference.",MATCH(\$C$rowNumber,'Referensi Pegawai'!\$A\$3:\$A\$$lastReference,0))";
                    }
                    $formula = match ($column) {
                        'A' => 'ROW()-2',
                        // The text marker prevents compatible calculation engines
                        // from coercing accounts such as 001234 into numbers.
                        'D' => 'IF(LEN("R"&E'.$rowNumber.')<4,"",MID("R"&E'.$rowNumber.',2,3))',
                        'Z' => 'SUM(J'.$rowNumber.',N'.$rowNumber.':Y'.$rowNumber.')',
                        'AF' => 'SUM(AA'.$rowNumber.':AE'.$rowNumber.')',
                        'AG' => 'Z'.$rowNumber.'-AF'.$rowNumber,
                        'AJ' => "'Referensi Pegawai'!\$AL\$2",
                        // Preserve missing master fields as blank rather than silently
                        // converting an unavailable salary/account into a valid zero.
                        default => 'IFERROR(IF('.$lookupValue.'="","",'.$lookupValue.($isText ? '&""' : '').'),"")',
                    };
                    $cell->setAttribute('t', 'str');
                    $expression = $template->createElementNS(self::NS, 'f');
                    $expression->appendChild($template->createTextNode($column === 'D' ? $formula : 'IF($C'.$rowNumber.'="","",'.$formula.')'));
                    $cell->appendChild($expression);
                    $cell->appendChild($template->createElementNS(self::NS, 'v', ''));
                }
                if ($rowNumber === 3) { $exampleRow = clone $row; }
                $this->writeRow($template, $row, $templateRows);
            }
            $this->text($this->cell($template, $data, 1, 'A'), 'DATA PEGAWAI');
            $this->dimension($template, 'A1:AJ'.$lastInput);
            $this->dimension($ref, 'A1:AL'.max($lastReference, 7));
            $this->freeze($template);
            $this->freeze($ref);
            $validation = $template->createElementNS(self::NS, 'dataValidations');
            $validation->setAttribute('count', '1');
            $rule = $template->createElementNS(self::NS, 'dataValidation');
            foreach (['type' => 'list', 'allowBlank' => '1', 'showInputMessage' => '1', 'showErrorMessage' => '1', 'errorStyle' => 'stop', 'sqref' => 'C3:C'.$lastInput, 'promptTitle' => 'ID Pegawai', 'prompt' => 'Pilih ID dari daftar pegawai aktif. Data referensi terisi otomatis.', 'errorTitle' => 'ID tidak tersedia', 'error' => 'Pilih ID pegawai aktif dari daftar template ini.'] as $key => $value) {
                $rule->setAttribute($key, $value);
            }
            $rule->appendChild($template->createElementNS(self::NS, 'formula1', 'PayrollEmployeeIds'));
            $validation->appendChild($rule);
            if ($employees !== []) {
                $this->insertBeforeTail($template, $validation);
            }
            $this->addReferenceMetadata($workbook, $relations, $types, $lastReference);
            $example = $this->example($template, $exampleRow, $employees, $date);
            foreach (['xl/workbook.xml' => $workbook, 'xl/_rels/workbook.xml.rels' => $relations, '[Content_Types].xml' => $types, 'xl/styles.xml' => $styles, $examplePath => $example] as $part => $doc) {
                if (! $zip->addFromString($part, $doc->saveXML(), ZipArchive::FL_OVERWRITE)) {
                    throw new RuntimeException('Template payroll tidak dapat disimpan.');
                }
            }
            foreach ([$sourcePath => [$template, $templateRows], 'xl/worksheets/payroll-reference.xml' => [$ref, $referenceRows]] as $part => [$layout, $rows]) {
                $file = $this->worksheetFile($layout, $rows);
                $scratch[] = $file;
                if (! $zip->addFile($file, $part)) {
                    throw new RuntimeException('Template payroll tidak dapat disimpan.');
                }
            }
            if (! $zip->close()) { throw new RuntimeException('Template payroll tidak dapat disimpan.'); }
            return $path;
        } catch (\Throwable $exception) {
            if ($zip->status === ZipArchive::ER_OK) {
                $zip->close();
            }
            @unlink($path);
            throw $exception;
        } finally {
            foreach ($streams as $stream) { fclose($stream); }
            foreach ($scratch as $file) { @unlink($file); }
        }
    }

    /** @return resource */
    private function rowStream()
    {
        $stream = tmpfile();
        if ($stream === false) { throw new RuntimeException('File sementara payroll tidak dapat dibuat.'); }
        return $stream;
    }

    private function writeRow(DOMDocument $doc, DOMElement $row, $stream): void
    {
        $this->write($stream, $doc->saveXML($row));
        $row->parentNode->removeChild($row);
    }

    private function write($stream, string $value): void
    {
        $length = strlen($value);
        for ($offset = 0; $offset < $length; $offset += $written) {
            $written = fwrite($stream, substr($value, $offset));
            if ($written === false || $written === 0) { throw new RuntimeException('File sementara payroll tidak dapat ditulis.'); }
        }
    }

    private function worksheetFile(DOMDocument $layout, $rows): string
    {
        $data = $this->xpath($layout)->query('/m:worksheet/m:sheetData')->item(0);
        $marker = $layout->createComment('simpeg-payroll-streamed-rows');
        $data->appendChild($marker);
        [$before, $after] = explode('<!--simpeg-payroll-streamed-rows-->', $layout->saveXML(), 2);
        $data->removeChild($marker);
        $file = tempnam(sys_get_temp_dir(), 'simpeg-payroll-sheet-');
        if ($file === false) { throw new RuntimeException('File sementara payroll tidak dapat dibuat.'); }
        $output = fopen($file, 'wb');
        if ($output === false) { @unlink($file); throw new RuntimeException('File sementara payroll tidak dapat dibuka.'); }
        try {
            $this->write($output, $before);
            rewind($rows);
            if (stream_copy_to_stream($rows, $output) === false) { throw new RuntimeException('Isi sheet payroll tidak dapat disimpan.'); }
            $this->write($output, $after);
            return $file;
        } catch (\Throwable $exception) {
            @unlink($file);
            throw $exception;
        } finally { fclose($output); }
    }

    /** Text input format preserves leading zeros in manually entered accounts. */
    private function accountStyle(DOMDocument $styles): int
    {
        $formats = $styles->getElementsByTagNameNS(self::NS, 'cellXfs')->item(0);
        $account = $formats->getElementsByTagNameNS(self::NS, 'xf')->item(1)->cloneNode(true);
        $account->setAttribute('numFmtId', '49');
        $account->setAttribute('applyNumberFormat', '1');
        $id = $formats->childElementCount;
        $formats->appendChild($account);
        $formats->setAttribute('count', (string) $formats->childElementCount);
        return $id;
    }

    private function example(DOMDocument $template, DOMElement $exampleRow, array $employees, string $date): DOMDocument
    {
        $example = clone $template;
        $xp = $this->xpath($example);
        $data = $xp->query('/m:worksheet/m:sheetData')->item(0);
        $data->appendChild($example->importNode($exampleRow, true));
        // Prefer a complete saved master for the worked example; all candidates
        // already belong to the downloader's allowed employee scope.
        $sample = $employees[0] ?? null;
        foreach ($employees as $employee) {
            if ($employee[13] !== null) {
                $sample = $employee;
                break;
            }
        }
        if ($sample !== null) {
            $values = $sample;
            $values[0] = 1;
            $values[3] = '001';
            $values[4] = '00123456789';
            $values[25] = round((float) ($sample[9] ?? 0) + array_sum(array_slice($sample, 13, 12)), 2);
            $values[31] = round(array_sum(array_slice($sample, 26, 5)), 2);
            $values[32] = round($values[25] - $values[31], 2);
            $values[35] = $date;
            foreach ($values as $index => $value) {
                $column = $this->column($index + 1);
                if (in_array($column, ['C', 'E', 'AH'], true)) {
                    $this->text($this->cell($example, $data, 3, $column), (string) $value);
                    continue;
                }
                // Keep the same live formulas as Template Import, with cached
                // results so the initial example is also visible in XLSX readers.
                $cell = $xp->query('m:row[@r="3"]/m:c[@r="'.$column.'3"]', $data)->item(0);
                $cell->setAttribute('t', $value !== null && is_numeric($value) && ! in_array($column, self::TEXT_COLUMNS, true) && $column !== 'AJ' ? 'n' : 'str');
                $cached = $cell->getElementsByTagNameNS(self::NS, 'v')->item(0);
                $cached->textContent = (string) ($value ?? '');
            }
        }
        $this->text($this->cell($example, $data, 1, 'A'), 'CONTOH PENGISIAN');
        foreach ($example->getElementsByTagNameNS(self::NS, 'dataValidation') as $rule) {
            $rule->setAttribute('sqref', 'C3');
        }
        $guidance = [
            'PANDUAN PENGISIAN TEMPLATE PAYROLL',
            $sample === null ? 'Tidak ada pegawai aktif dalam cakupan akses. Unduh ulang setelah data pegawai tersedia.' : 'Pegawai baris 3 berasal dari database akun Anda. Rekening 00123456789 hanya contoh fiktif, bukan rekening pegawai.',
            '1. Di Template Import, pilih atau ketik ID Pegawai pada kolom C mulai baris 3. Satu baris untuk satu pegawai.',
            '2. Kode kantor, unit kerja, nama, jabatan, status, dan nominal master mengikuti data database saat diunduh.',
            '3. Referensi mengikuti database saat diunduh, bukan koneksi langsung. Unduh ulang jika data master berubah.',
            '4. Isi nomor rekening secara manual pada E. Kode kantor rekening D mengambil 3 digit awal; rekening tabungan AH juga manual.',
            '5. Nominal bulanan boleh ditimpa. Jumlah gaji, jumlah potongan, dan gaji bersih dihitung otomatis.',
            '6. Tanggal gajian awal '.$date.'. Ubah Referensi Pegawai!AL2 atau tanggal per baris sesuai periode import.',
            '7. Masa kerja diisi bila diperlukan. Jumlah keluarga tidak otomatis menghitung nominal tunjangan.',
            '8. Pertahankan nol di depan kode/rekening dan susunan header. Jangan hapus sheet Referensi Pegawai.',
            '9. Simpan sebagai XLSX di Excel setelah formula terhitung, lalu unggah dan periksa preview sebelum simpan.',
            'Sheet ini hanya panduan. Gunakan Template Import untuk data payroll; tidak perlu menyalin baris contoh.',
        ];
        $merges = $example->getElementsByTagNameNS(self::NS, 'mergeCells')->item(0);
        foreach ($guidance as $offset => $text) {
            $number = $offset + 5;
            $cell = $this->cell($example, $data, $number, 'A');
            $cell->setAttribute('s', $offset === 0 ? '3' : '0');
            $this->text($cell, $text);
            $row = $cell->parentNode;
            $row->setAttribute('ht', '24');
            $row->setAttribute('customHeight', '1');
            $merge = $example->createElementNS(self::NS, 'mergeCell');
            $merge->setAttribute('ref', 'A'.$number.':M'.$number);
            $merges->appendChild($merge);
        }
        $merges->setAttribute('count', (string) $merges->getElementsByTagNameNS(self::NS, 'mergeCell')->length);
        $this->dimension($example, 'A1:AJ'.(count($guidance) + 4));
        return $example;
    }

    private function addReferenceMetadata(DOMDocument $workbook, DOMDocument $relations, DOMDocument $types, int $last): void
    {
        $id = 'rIdPayrollReference';
        $relation = $relations->createElementNS(self::PKG, 'Relationship');
        $relation->setAttribute('Id', $id);
        $relation->setAttribute('Type', self::REL.'/worksheet');
        $relation->setAttribute('Target', 'worksheets/payroll-reference.xml');
        $relations->documentElement->appendChild($relation);
        $sheets = $workbook->getElementsByTagNameNS(self::NS, 'sheets')->item(0);
        $sheet = $workbook->createElementNS(self::NS, 'sheet');
        $sheet->setAttribute('name', 'Referensi Pegawai');
        $sheet->setAttribute('sheetId', '3');
        $sheet->setAttributeNS(self::REL, 'r:id', $id);
        $sheets->appendChild($sheet);
        $names = $workbook->getElementsByTagNameNS(self::NS, 'definedNames')->item(0);
        if (! $names) {
            $names = $workbook->createElementNS(self::NS, 'definedNames');
            $sheets->parentNode->insertBefore($names, $sheets->nextSibling);
        }
        $name = $workbook->createElementNS(self::NS, 'definedName');
        $name->setAttribute('name', 'PayrollEmployeeIds');
        $name->appendChild($workbook->createTextNode("'Referensi Pegawai'!\$A\$3:\$A\$$last"));
        $names->appendChild($name);
        $calc = $workbook->getElementsByTagNameNS(self::NS, 'calcPr')->item(0);
        if (! $calc) {
            $calc = $workbook->createElementNS(self::NS, 'calcPr');
            $workbook->documentElement->appendChild($calc);
        }
        foreach (['calcMode' => 'autoNoTable', 'fullCalcOnLoad' => '1', 'forceFullCalc' => '1', 'iterate' => '1', 'iterateCount' => '100', 'iterateDelta' => '0.001'] as $key => $value) {
            $calc->setAttribute($key, $value);
        }
        $override = $types->createElementNS('http://schemas.openxmlformats.org/package/2006/content-types', 'Override');
        $override->setAttribute('PartName', '/xl/worksheets/payroll-reference.xml');
        $override->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml');
        $types->documentElement->appendChild($override);
    }

    private function xml(ZipArchive $zip, string $part): DOMDocument
    {
        $document = new DOMDocument;
        if (! $document->loadXML($zip->getFromName($part))) {
            throw new RuntimeException('Struktur template tidak valid: '.$part);
        }
        return $document;
    }

    private function xpath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('m', self::NS);
        return $xp;
    }

    private function clearRows(DOMDocument $doc): void
    {
        $xp = $this->xpath($doc);
        foreach (iterator_to_array($xp->query('/m:worksheet/m:sheetData/m:row')) as $row) {
            if ((int) $row->getAttribute('r') >= 3) {
                $row->parentNode->removeChild($row);
            }
        }
        foreach (['dataValidations', 'conditionalFormatting', 'autoFilter', 'tableParts', 'extLst'] as $tag) {
            foreach (iterator_to_array($doc->getElementsByTagNameNS(self::NS, $tag)) as $node) {
                $node->parentNode->removeChild($node);
            }
        }
    }

    private function row(DOMDocument $doc, DOMElement $data, int $number, ?DOMElement $style = null): DOMElement
    {
        $row = $style
            ? ($style->ownerDocument === $doc ? $style->cloneNode(true) : $doc->importNode($style, true))
            : $doc->createElementNS(self::NS, 'row');
        $row->setAttribute('r', (string) $number);
        foreach (iterator_to_array($row->childNodes) as $cell) {
            if ($cell instanceof DOMElement) {
                $cell->setAttribute('r', preg_replace('/\d+/', '', $cell->getAttribute('r')).$number);
                $this->clearCell($cell);
            }
        }
        $data->appendChild($row);
        return $row;
    }

    private function cell(DOMDocument $doc, DOMElement $data, int $number, string $column): DOMElement
    {
        // Rows are appended in ascending order; current rows are usually last.
        $row = $data->lastChild;
        if (! $row instanceof DOMElement || $row->getAttribute('r') !== (string) $number) {
            $row = $this->xpath($doc)->query('m:row[@r="'.$number.'"]', $data)->item(0);
        }
        if (! $row) {
            $row = $this->row($doc, $data, $number);
            foreach ($data->childNodes as $existing) {
                if ($existing instanceof DOMElement && (int) $existing->getAttribute('r') > $number) {
                    $data->insertBefore($row, $existing);
                    break;
                }
            }
        }
        foreach ($row->childNodes as $cell) {
            if ($cell instanceof DOMElement && $cell->getAttribute('r') === $column.$number) {
                $this->clearCell($cell);
                return $cell;
            }
        }
        $cell = $doc->createElementNS(self::NS, 'c');
        $cell->setAttribute('r', $column.$number);
        $row->appendChild($cell);
        return $cell;
    }

    private function clearCell(DOMElement $cell): void
    {
        while ($cell->firstChild) {
            $cell->removeChild($cell->firstChild);
        }
        $cell->removeAttribute('t');
    }

    private function text(DOMElement $cell, string $value): void
    {
        $cell->setAttribute('t', 'inlineStr');
        $inline = $cell->ownerDocument->createElementNS(self::NS, 'is');
        $text = $cell->ownerDocument->createElementNS(self::NS, 't');
        $text->appendChild($cell->ownerDocument->createTextNode($value));
        $inline->appendChild($text);
        $cell->appendChild($inline);
    }

    private function column(int $number): string
    {
        $column = '';
        while ($number > 0) {
            $number--;
            $column = chr(65 + $number % 26).$column;
            $number = intdiv($number, 26);
        }
        return $column;
    }

    private function dimension(DOMDocument $doc, string $range): void
    {
        $dimension = $doc->getElementsByTagNameNS(self::NS, 'dimension')->item(0);
        if (! $dimension) {
            $dimension = $doc->createElementNS(self::NS, 'dimension');
            $next = $this->xpath($doc)->query('/m:worksheet/*[not(self::m:sheetPr)]')->item(0);
            $doc->documentElement->insertBefore($dimension, $next);
        }
        $dimension->setAttribute('ref', $range);
    }

    private function freeze(DOMDocument $doc): void
    {
        $view = $doc->getElementsByTagNameNS(self::NS, 'sheetView')->item(0);
        if (! $view) {
            $views = $doc->createElementNS(self::NS, 'sheetViews');
            $view = $doc->createElementNS(self::NS, 'sheetView');
            $view->setAttribute('workbookViewId', '0');
            $views->appendChild($view);
            $next = $this->xpath($doc)->query('/m:worksheet/*[not(self::m:sheetPr or self::m:dimension)]')->item(0);
            $doc->documentElement->insertBefore($views, $next);
        }
        foreach (iterator_to_array($view->childNodes) as $node) { $view->removeChild($node); }
        $view->setAttribute('showGridLines', '0');
        $pane = $doc->createElementNS(self::NS, 'pane');
        foreach (['xSplit' => '3', 'ySplit' => '2', 'topLeftCell' => 'D3', 'activePane' => 'bottomRight', 'state' => 'frozen'] as $key => $value) { $pane->setAttribute($key, $value); }
        $view->appendChild($pane);
    }

    private function insertBeforeTail(DOMDocument $doc, DOMElement $node): void
    {
        $tails = ['hyperlinks', 'printOptions', 'pageMargins', 'pageSetup', 'headerFooter', 'drawing', 'legacyDrawing', 'legacyDrawingHF', 'picture', 'oleObjects', 'controls', 'webPublishItems', 'tableParts', 'extLst'];
        foreach ($doc->documentElement->childNodes as $child) {
            if ($child instanceof DOMElement && in_array($child->localName, $tails, true)) {
                $doc->documentElement->insertBefore($node, $child);
                return;
            }
        }
        $doc->documentElement->appendChild($node);
    }
}
