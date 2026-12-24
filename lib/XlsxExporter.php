<?php
/**
 * Generator file Excel (.xlsx / OpenXML) ringan tanpa Composer.
 * Mendukung satu maupun banyak worksheet; membutuhkan ekstensi ZipArchive standar PHP.
 */
class XlsxExporter
{
    /**
     * Menghasilkan isi biner file .xlsx untuk satu worksheet.
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     * @param string $sheetName
     * @return string
     */
    public static function build(array $headers, array $rows, string $sheetName = 'Rekap Kehadiran'): string
    {
        return self::buildSheets([
            [
                'name'    => $sheetName,
                'headers' => $headers,
                'rows'    => $rows,
            ],
        ]);
    }

    /**
     * Menghasilkan isi biner file .xlsx untuk satu atau lebih worksheet.
     *
     * @param array<int, array{name?: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}> $sheets
     * @return string
     */
    public static function buildSheets(array $sheets): string
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi ZipArchive PHP tidak tersedia di server.');
        }
        if (count($sheets) === 0) {
            throw new InvalidArgumentException('Minimal satu worksheet wajib disediakan.');
        }

        $normalizedSheets = [];
        $usedNames = [];
        foreach ($sheets as $idx => $sheet) {
            $baseName = self::sanitizeSheetName((string)($sheet['name'] ?? ('Sheet ' . ($idx + 1))));
            $finalName = $baseName;
            $suffix = 2;
            while (isset($usedNames[strtolower($finalName)])) {
                $cut = max(1, 31 - strlen(' ' . $suffix));
                $finalName = (function_exists('mb_substr') ? mb_substr($baseName, 0, $cut, 'UTF-8') : substr($baseName, 0, $cut)) . ' ' . $suffix;
                $suffix++;
            }
            $usedNames[strtolower($finalName)] = true;

            $headers = $sheet['headers'] ?? [];
            $rows = $sheet['rows'] ?? [];
            $metaRows = $sheet['metaRows'] ?? [];
            $colCount = count($headers);

            $colWidths = [];
            for ($i = 0; $i < $colCount; $i++) {
                $colWidths[$i] = self::strLenSafe((string)$headers[$i]) + 4;
            }
            foreach ($rows as $row) {
                for ($i = 0; $i < $colCount; $i++) {
                    $val = isset($row[$i]) ? (string)$row[$i] : '';
                    $len = self::strLenSafe($val) + 3;
                    if ($len > $colWidths[$i]) {
                        $colWidths[$i] = $len;
                    }
                }
            }
            foreach ($colWidths as $i => $w) {
                $colWidths[$i] = max(10, min(42, $w));
            }

            $normalizedSheets[] = [
                'name'      => $finalName,
                'headers'   => $headers,
                'rows'      => $rows,
                'metaRows'  => $metaRows,
                'colWidths' => $colWidths,
            ];
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('Gagal membuat file sementara untuk ekspor .xlsx.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            throw new RuntimeException('Gagal membuka arsip .xlsx sementara.');
        }

        $sheetCount = count($normalizedSheets);
        $zip->addFromString('[Content_Types].xml', self::contentTypesXml($sheetCount));
        $zip->addFromString('_rels/.rels', self::rootRelsXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml($normalizedSheets));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml($sheetCount));
        $zip->addFromString('xl/styles.xml', self::stylesXml());

        foreach ($normalizedSheets as $idx => $s) {
            $sheetNum = $idx + 1;
            $zip->addFromString(
                'xl/worksheets/sheet' . $sheetNum . '.xml',
                self::worksheetXml($s['headers'], $s['rows'], $s['colWidths'], $s['metaRows'])
            );
        }

        $zip->close();

        $binary = file_get_contents($tmpFile);
        @unlink($tmpFile);

        if ($binary === false) {
            throw new RuntimeException('Gagal membaca hasil file .xlsx.');
        }

        return $binary;
    }

    /**
     * Mengirimkan file .xlsx satu sheet sebagai unduhan HTTP.
     *
     * @param string $filename
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     * @param string $sheetName
     */
    public static function download(string $filename, array $headers, array $rows, string $sheetName = 'Rekap Kehadiran'): void
    {
        self::downloadSheets($filename, [
            [
                'name'    => $sheetName,
                'headers' => $headers,
                'rows'    => $rows,
            ],
        ]);
    }

    /**
     * Mengirimkan file .xlsx multi-sheet sebagai unduhan HTTP.
     *
     * @param string $filename
     * @param array<int, array{name?: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}> $sheets
     */
    public static function downloadSheets(string $filename, array $sheets): void
    {
        $binary = self::buildSheets($sheets);
        $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
        if (!str_ends_with(strtolower($safeFilename), '.xlsx')) {
            $safeFilename .= '.xlsx';
        }

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
        header('Content-Length: ' . strlen($binary));
        header('Cache-Control: max-age=0');
        echo $binary;
        exit;
    }

    /**
     * Menghasilkan isi biner file .xlsx berformat matriks bulanan (NO | NAMA | TANGGAL -> hari -> IN | OUT).
     *
     * @param string $sheetName Nama tab worksheet (mis. "Desember")
     * @param string $titleLine1 Judul baris 1 (mis. "REKAP ABSENSI MAGANG BEKASI")
     * @param string $titleLine2 Judul baris 2 (mis. "DESEMBER 2026")
     * @param array<int, array{day: int, date: string}> $dates Daftar tanggal yang ditampilkan sebagai kolom
     * @param array<int, array{nama: string, cells: array<string, array{in: string, out: string, inStyle?: int, outStyle?: int}>}> $participants
     * @param string $legendNote Catatan singkat di bawah tabel
     * @return string
     */
    public static function buildMonthlyMatrix(
        string $sheetName,
        string $titleLine1,
        string $titleLine2,
        array $dates,
        array $participants,
        string $legendNote = ''
    ): string {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi ZipArchive PHP tidak tersedia di server.');
        }

        $safeSheetName = self::sanitizeSheetName($sheetName);
        $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_m_');
        if ($tmpFile === false) {
            throw new RuntimeException('Gagal membuat file sementara untuk ekspor .xlsx.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            throw new RuntimeException('Gagal membuka arsip .xlsx sementara.');
        }

        $zip->addFromString('[Content_Types].xml', self::contentTypesXml(1));
        $zip->addFromString('_rels/.rels', self::rootRelsXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml([['name' => $safeSheetName]]));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml(1));
        $zip->addFromString('xl/styles.xml', self::stylesXml());
        $zip->addFromString(
            'xl/worksheets/sheet1.xml',
            self::monthlyMatrixWorksheetXml($titleLine1, $titleLine2, $dates, $participants, $legendNote)
        );
        $zip->close();

        $binary = file_get_contents($tmpFile);
        @unlink($tmpFile);

        if ($binary === false) {
            throw new RuntimeException('Gagal membaca hasil file .xlsx.');
        }

        return $binary;
    }

    /**
     * Mengirimkan file .xlsx matriks bulanan sebagai unduhan HTTP.
     *
     * @param string $filename
     * @param string $sheetName
     * @param string $titleLine1
     * @param string $titleLine2
     * @param array<int, array{day: int, date: string}> $dates
     * @param array<int, array{nama: string, cells: array<string, array{in: string, out: string, inStyle?: int, outStyle?: int}>}> $participants
     * @param string $legendNote
     */
    public static function downloadMonthlyMatrix(
        string $filename,
        string $sheetName,
        string $titleLine1,
        string $titleLine2,
        array $dates,
        array $participants,
        string $legendNote = ''
    ): void {
        $binary = self::buildMonthlyMatrix($sheetName, $titleLine1, $titleLine2, $dates, $participants, $legendNote);
        $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
        if (!str_ends_with(strtolower($safeFilename), '.xlsx')) {
            $safeFilename .= '.xlsx';
        }

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
        header('Content-Length: ' . strlen($binary));
        header('Cache-Control: max-age=0');
        echo $binary;
        exit;
    }

    private static function strLenSafe(string $text): int
    {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    private static function sanitizeSheetName(string $name): string
    {
        $clean = preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', trim($name));
        $clean = preg_replace('/\s+/', ' ', $clean);
        $clean = function_exists('mb_substr') ? mb_substr($clean, 0, 31, 'UTF-8') : substr($clean, 0, 31);
        return $clean !== '' ? $clean : 'Rekap';
    }

    private static function xmlEscape(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
        return htmlspecialchars($cleaned, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function guardFormula(string $value): string
    {
        if ($value === '' || $value === '-') {
            return $value;
        }
        if (in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'" . $value;
        }
        return $value;
    }

    private static function colLetter(int $index): string
    {
        $letter = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $num = intdiv($num - 1, 26);
        }
        return $letter;
    }

    private static function contentTypesXml(int $sheetCount): string
    {
        $overrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $overrides .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . $overrides
            . '</Types>';
    }

    private static function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    /**
     * @param array<int, array{name: string}> $sheets
     */
    private static function workbookXml(array $sheets): string
    {
        $sheetTags = '';
        foreach ($sheets as $idx => $s) {
            $sheetNum = $idx + 1;
            $sheetTags .= '<sheet name="' . self::xmlEscape($s['name']) . '" sheetId="' . $sheetNum . '" r:id="rId' . $sheetNum . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheetTags . '</sheets>'
            . '</workbook>';
    }

    private static function workbookRelsXml(int $sheetCount): string
    {
        $rels = '';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $styleRid = $sheetCount + 1;
        $rels .= '<Relationship Id="rId' . $styleRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    private static function stylesXml(): string
    {
        // Style 0: default
        // Style 1: header navy (#1F435D) putih bold
        // Style 2: isi tabel border tipis
        // Style 3: banner info periode (#EBF1F6) teks navy bold
        // Style 4: judul matriks bold 12pt center (tanpa border)
        // Style 5: header matriks bold 10pt center + border tipis hitam/slate (#1F2937) + fill abu terang (#F3F6FA)
        // Style 6: sel data matriks center + border tipis (#94A3B8)
        // Style 7: sel nama matriks rata kiri + border tipis (#94A3B8)
        // Style 8: sel pulang lebih awal (fill #FEF7E6, teks #92400E bold, center, border tipis)
        // Style 9: sel sakit (fill #EBF1F6, teks #1F435D bold, center, border tipis)
        // Style 10: sel izin (fill #F3F4F6, teks #374151 bold, center, border tipis)
        // Style 11: keterangan bawah tabel (teks 9pt #4A5B6B rata kiri)
        // Style 12: header kolom merah Sabtu/Minggu (fill #DC2626, teks putih bold, border gelap, center)
        // Style 13: sel isi kolom merah Sabtu/Minggu (fill #DC2626, teks putih bold, border tipis, center)
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="7">'
            . '<font><sz val="10"/><color rgb="FF102130"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FF1F435D"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="12"/><color rgb="FF102130"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FF102130"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FF92400E"/><name val="Calibri"/></font>'
            . '<font><sz val="9"/><color rgb="FF4A5B6B"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="8">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F435D"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEBF1F6"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF3F6FA"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEF7E6"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF3F4F6"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDC2626"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="4">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFD5DEE7"/></left>'
            . '<right style="thin"><color rgb="FFD5DEE7"/></right>'
            . '<top style="thin"><color rgb="FFD5DEE7"/></top>'
            . '<bottom style="thin"><color rgb="FFD5DEE7"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '<border>'
            . '<left style="thin"><color rgb="FF334155"/></left>'
            . '<right style="thin"><color rgb="FF334155"/></right>'
            . '<top style="thin"><color rgb="FF334155"/></top>'
            . '<bottom style="thin"><color rgb="FF334155"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '<border>'
            . '<left style="thin"><color rgb="FF94A3B8"/></left>'
            . '<right style="thin"><color rgb="FF94A3B8"/></right>'
            . '<top style="thin"><color rgb="FF94A3B8"/></top>'
            . '<bottom style="thin"><color rgb="FF94A3B8"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="14">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="4" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="3" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="3" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="5" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="4" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="6" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="1" fillId="7" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="1" fillId="7" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     * @param array<int, int> $colWidths
     * @param array<int, string> $metaRows
     */
    private static function worksheetXml(array $headers, array $rows, array $colWidths, array $metaRows = []): string
    {
        $colCount = max(1, count($headers));
        $lastCol = self::colLetter($colCount - 1);
        $metaCount = count($metaRows);
        $headerRowNum = $metaCount + 1;
        $firstDataRowNum = $headerRowNum + 1;

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="' . $headerRowNum . '" topLeftCell="A' . $firstDataRowNum . '" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>';

        $xml .= '<cols>';
        foreach ($colWidths as $i => $w) {
            $colNum = $i + 1;
            $xml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . $w . '" customWidth="1"/>';
        }
        $xml .= '</cols>';

        $xml .= '<sheetData>';

        $merges = [];
        $currentRow = 1;
        foreach ($metaRows as $metaText) {
            $xml .= '<row r="' . $currentRow . '" ht="22" customHeight="1">';
            $xml .= '<c r="A' . $currentRow . '" t="inlineStr" s="3"><is><t>'
                . self::xmlEscape(self::guardFormula((string)$metaText))
                . '</t></is></c>';
            for ($cIdx = 1; $cIdx < $colCount; $cIdx++) {
                $xml .= '<c r="' . self::colLetter($cIdx) . $currentRow . '" s="3"/>';
            }
            $xml .= '</row>';
            if ($colCount > 1) {
                $merges[] = 'A' . $currentRow . ':' . $lastCol . $currentRow;
            }
            $currentRow++;
        }

        $xml .= '<row r="' . $headerRowNum . '" ht="24" customHeight="1">';
        foreach ($headers as $cIdx => $title) {
            $ref = self::colLetter($cIdx) . $headerRowNum;
            $xml .= '<c r="' . $ref . '" t="inlineStr" s="1"><is><t>'
                . self::xmlEscape((string)$title)
                . '</t></is></c>';
        }
        $xml .= '</row>';

        $rowNum = $firstDataRowNum;
        foreach ($rows as $row) {
            $xml .= '<row r="' . $rowNum . '">';
            foreach ($headers as $cIdx => $_) {
                $ref = self::colLetter($cIdx) . $rowNum;
                $val = $row[$cIdx] ?? '';
                if (is_int($val) || is_float($val)) {
                    $xml .= '<c r="' . $ref . '" t="n" s="2"><v>' . $val . '</v></c>';
                } else {
                    $safeStr = self::guardFormula((string)$val);
                    $xml .= '<c r="' . $ref . '" t="inlineStr" s="2"><is><t>'
                        . self::xmlEscape($safeStr)
                        . '</t></is></c>';
                }
            }
            $xml .= '</row>';
            $rowNum++;
        }

        $xml .= '</sheetData>';

        if (count($merges) > 0) {
            $xml .= '<mergeCells count="' . count($merges) . '">';
            foreach ($merges as $refRange) {
                $xml .= '<mergeCell ref="' . $refRange . '"/>';
            }
            $xml .= '</mergeCells>';
        }

        $xml .= '</worksheet>';
        return $xml;
    }

    /**
     * @param string $titleLine1
     * @param string $titleLine2
     * @param array<int, array{day: int, date: string}> $dates
     * @param array<int, array{nama: string, cells: array<string, array{in: string, out: string, inStyle?: int, outStyle?: int}>}> $participants
     * @param string $legendNote
     */
    private static function monthlyMatrixWorksheetXml(
        string $titleLine1,
        string $titleLine2,
        array $dates,
        array $participants,
        string $legendNote = ''
    ): string {
        $dateCount = count($dates);
        $totalCols = 2 + ($dateCount * 2);
        $lastCol = self::colLetter(max(1, $totalCols - 1));

        $maxNamaLen = 14;
        foreach ($participants as $p) {
            $len = self::strLenSafe((string)($p['nama'] ?? ''));
            if ($len + 4 > $maxNamaLen) {
                $maxNamaLen = $len + 4;
            }
        }
        $namaWidth = max(16, min(32, $maxNamaLen));

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane xSplit="2" ySplit="6" topLeftCell="C7" activePane="bottomRight" state="frozen"/>'
            . '</sheetView></sheetViews>';

        $xml .= '<cols>'
            . '<col min="1" max="1" width="5" customWidth="1"/>'
            . '<col min="2" max="2" width="' . $namaWidth . '" customWidth="1"/>';
        if ($dateCount > 0) {
            $xml .= '<col min="3" max="' . $totalCols . '" width="7.5" customWidth="1"/>';
        }
        $xml .= '</cols>';

        $merges = [];
        $xml .= '<sheetData>';

        // Baris 1: Judul Utama (REKAP ABSENSI MAGANG BEKASI)
        $xml .= '<row r="1" ht="22" customHeight="1">'
            . '<c r="A1" t="inlineStr" s="4"><is><t>' . self::xmlEscape($titleLine1) . '</t></is></c>'
            . '</row>';
        if ($totalCols > 1) {
            $merges[] = 'A1:' . $lastCol . '1';
        }

        // Baris 2: Subjudul Bulan & Tahun (mis. DESEMBER 2026)
        $xml .= '<row r="2" ht="20" customHeight="1">'
            . '<c r="A2" t="inlineStr" s="4"><is><t>' . self::xmlEscape($titleLine2) . '</t></is></c>'
            . '</row>';
        if ($totalCols > 1) {
            $merges[] = 'A2:' . $lastCol . '2';
        }

        // Baris 3: Spasi pemisah tipis
        $xml .= '<row r="3" ht="10" customHeight="1"/>';

        // Baris 4: Header NO | NAMA | TANGGAL (merged across all date cols)
        $xml .= '<row r="4" ht="20" customHeight="1">'
            . '<c r="A4" t="inlineStr" s="5"><is><t>NO</t></is></c>'
            . '<c r="B4" t="inlineStr" s="5"><is><t>NAMA</t></is></c>';
        if ($dateCount > 0) {
            $xml .= '<c r="C4" t="inlineStr" s="5"><is><t>TANGGAL</t></is></c>';
            for ($cIdx = 3; $cIdx < $totalCols; $cIdx++) {
                $xml .= '<c r="' . self::colLetter($cIdx) . '4" s="5"/>';
            }
            $merges[] = 'C4:' . $lastCol . '4';
        }
        $xml .= '</row>';

        // Baris 5: Nomor Tanggal (tiap tanggal di-merge 2 kolom: IN & OUT)
        $xml .= '<row r="5" ht="19" customHeight="1">'
            . '<c r="A5" s="5"/>'
            . '<c r="B5" s="5"/>';
        foreach ($dates as $i => $dInfo) {
            $cInIdx = 2 + ($i * 2);
            $cOutIdx = $cInIdx + 1;
            $cIn = self::colLetter($cInIdx);
            $cOut = self::colLetter($cOutIdx);
            $hdrStyle = !empty($dInfo['isRed']) ? 12 : 5;
            $xml .= '<c r="' . $cIn . '5" t="n" s="' . $hdrStyle . '"><v>' . (int)$dInfo['day'] . '</v></c>'
                . '<c r="' . $cOut . '5" s="' . $hdrStyle . '"/>';
            $merges[] = $cIn . '5:' . $cOut . '5';
        }
        $xml .= '</row>';

        // Baris 6: Sub-header IN | OUT
        $xml .= '<row r="6" ht="19" customHeight="1">'
            . '<c r="A6" s="5"/>'
            . '<c r="B6" s="5"/>';
        foreach ($dates as $i => $dInfo) {
            $cIn = self::colLetter(2 + ($i * 2));
            $cOut = self::colLetter(3 + ($i * 2));
            $hdrStyle = !empty($dInfo['isRed']) ? 12 : 5;
            $xml .= '<c r="' . $cIn . '6" t="inlineStr" s="' . $hdrStyle . '"><is><t>IN</t></is></c>'
                . '<c r="' . $cOut . '6" t="inlineStr" s="' . $hdrStyle . '"><is><t>OUT</t></is></c>';
        }
        $xml .= '</row>';

        $merges[] = 'A4:A6';
        $merges[] = 'B4:B6';

        // Baris 7..N: Data Peserta Magang
        $rowNum = 7;
        foreach ($participants as $idx => $p) {
            $no = $idx + 1;
            $nama = self::guardFormula((string)($p['nama'] ?? ''));
            $cellsMap = $p['cells'] ?? [];

            $xml .= '<row r="' . $rowNum . '" ht="19" customHeight="1">'
                . '<c r="A' . $rowNum . '" t="n" s="6"><v>' . $no . '</v></c>'
                . '<c r="B' . $rowNum . '" t="inlineStr" s="7"><is><t>' . self::xmlEscape($nama) . '</t></is></c>';

            foreach ($dates as $i => $dInfo) {
                $dateKey = (string)$dInfo['date'];
                $isRedCol = !empty($dInfo['isRed']);
                $cIn = self::colLetter(2 + ($i * 2));
                $cOut = self::colLetter(3 + ($i * 2));

                $cellData = $cellsMap[$dateKey] ?? null;
                $valIn = $cellData ? (string)($cellData['in'] ?? '') : '';
                $valOut = $cellData ? (string)($cellData['out'] ?? '') : '';
                $styleIn = $isRedCol ? 13 : ($cellData && isset($cellData['inStyle']) ? (int)$cellData['inStyle'] : 6);
                $styleOut = $isRedCol ? 13 : ($cellData && isset($cellData['outStyle']) ? (int)$cellData['outStyle'] : 6);

                if ($valIn !== '') {
                    $xml .= '<c r="' . $cIn . $rowNum . '" t="inlineStr" s="' . $styleIn . '"><is><t>'
                        . self::xmlEscape(self::guardFormula($valIn))
                        . '</t></is></c>';
                } else {
                    $xml .= '<c r="' . $cIn . $rowNum . '" s="' . $styleIn . '"/>';
                }

                if ($valOut !== '') {
                    $xml .= '<c r="' . $cOut . $rowNum . '" t="inlineStr" s="' . $styleOut . '"><is><t>'
                        . self::xmlEscape(self::guardFormula($valOut))
                        . '</t></is></c>';
                } else {
                    $xml .= '<c r="' . $cOut . $rowNum . '" s="' . $styleOut . '"/>';
                }
            }

            $xml .= '</row>';
            $rowNum++;
        }

        if ($legendNote !== '') {
            $legendRow = $rowNum + 1;
            $xml .= '<row r="' . $legendRow . '" ht="18" customHeight="1">'
                . '<c r="A' . $legendRow . '" t="inlineStr" s="11"><is><t>' . self::xmlEscape($legendNote) . '</t></is></c>'
                . '</row>';
            if ($totalCols > 1) {
                $merges[] = 'A' . $legendRow . ':' . $lastCol . $legendRow;
            }
        }

        $xml .= '</sheetData>';

        if (count($merges) > 0) {
            $xml .= '<mergeCells count="' . count($merges) . '">';
            foreach ($merges as $refRange) {
                $xml .= '<mergeCell ref="' . $refRange . '"/>';
            }
            $xml .= '</mergeCells>';
        }

        $xml .= '</worksheet>';
        return $xml;
    }
}
