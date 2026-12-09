<?php
/**
 * SimplePdf - Minimal dependency-free PDF generator.
 *
 * Generates valid PDF 1.4 documents using the built-in core fonts
 * (Helvetica / Helvetica-Bold) with WinAnsiEncoding, so common
 * Latin-1 characters (å ä ö é ü ...) render correctly.
 *
 * Usage:
 *   $pdf = new SimplePdf();
 *   $pdf->text(50, 780, 'Invoice INV-2026-001', 18, true);
 *   $pdf->line(50, 770, 545, 770);
 *   $pdf->rect(50, 700, 495, 40, [0.95, 0.95, 0.97]);
 *   $bytes = $pdf->render();
 *
 * Coordinates are PDF points (1/72 inch) measured from the BOTTOM-left
 * corner of the page. Page size is A4 (595.28 x 841.89 pt).
 */

class SimplePdf {
    private $pageWidth = 595.28;
    private $pageHeight = 841.89;
    private $pages = [];      // array of content-stream strings
    private $current = '';    // content stream of the open page

    public function __construct() {
        $this->addPage();
    }

    public function getPageWidth()  { return $this->pageWidth; }
    public function getPageHeight() { return $this->pageHeight; }

    public function addPage() {
        if ($this->current !== '') {
            $this->pages[] = $this->current;
        }
        $this->current = '';
    }

    /**
     * Draw text at ($x, $y) using Helvetica ($bold=false) or Helvetica-Bold.
     * Text is converted from UTF-8 to Windows-1252 for WinAnsiEncoding.
     */
    public function text($x, $y, $string, $size = 10, $bold = false, $rgb = null) {
        $font = $bold ? 'F2' : 'F1';
        $encoded = $this->encodeText($string);
        $color = '';
        if ($rgb !== null) {
            $color = sprintf('%.3f %.3f %.3f rg ', $rgb[0], $rgb[1], $rgb[2]);
        }
        $this->current .= sprintf(
            "BT %s/%s %.2f Tf %.2f %.2f Td (%s) Tj ET\n",
            $color, $font, $size, $x, $y, $encoded
        );
    }

    /** Draw a horizontal/vertical line. */
    public function line($x1, $y1, $x2, $y2, $width = 0.8, $rgb = null) {
        $color = '0 0 0 RG';
        if ($rgb !== null) {
            $color = sprintf('%.3f %.3f %.3f RG', $rgb[0], $rgb[1], $rgb[2]);
        }
        $this->current .= sprintf(
            "%s %.2f w %.2f %.2f m %.2f %.2f l S\n",
            $color, $width, $x1, $y1, $x2, $y2
        );
    }

    /** Fill a rectangle (x, y = bottom-left). */
    public function rect($x, $y, $w, $h, $rgb) {
        $this->current .= sprintf(
            "%.3f %.3f %.3f rg %.2f %.2f %.2f %.2f re f\n",
            $rgb[0], $rgb[1], $rgb[2], $x, $y, $w, $h
        );
    }

    /** Finish the document and return raw PDF bytes. */
    public function render() {
        if ($this->current !== '') {
            $this->pages[] = $this->current;
            $this->current = '';
        }

        $objects = [];
        $pageCount = count($this->pages);

        // Object numbering:
        //   1 = Catalog, 2 = Pages, 3 = Font F1, 4 = Font F2,
        //   then per page i (0-based): page object = 5 + i*2, content = 6 + i*2
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";

        $kids = [];
        for ($i = 0; $i < $pageCount; $i++) {
            $kids[] = (5 + $i * 2) . ' 0 R';
        }
        $objects[2] = "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count {$pageCount} >>";

        $objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";

        for ($i = 0; $i < $pageCount; $i++) {
            $pageObj = 5 + $i * 2;
            $contObj = $pageObj + 1;
            $objects[$pageObj] =
                "<< /Type /Page /Parent 2 0 R " .
                "/MediaBox [0 0 " . sprintf('%.2f', $this->pageWidth) . " " . sprintf('%.2f', $this->pageHeight) . "] " .
                "/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> " .
                "/Contents {$contObj} 0 R >>";
            $stream = $this->pages[$i];
            $objects[$contObj] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        }

        ksort($objects);
        $count = count($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; // binary marker comment
        $offsets = [0]; // xref entry 0 is the free object
        $n = 0;
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
            $n = $num;
        }

        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . ($n + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $n; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . ($n + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefPos}\n%%EOF\n";

        return $pdf;
    }

    /**
     * Convert UTF-8 text to a PDF literal string in Windows-1252.
     */
    private function encodeText($string) {
        $s = (string) $string;
        if (function_exists('mb_convert_encoding')) {
            $s = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        } elseif (function_exists('iconv')) {
            $s = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s);
        } else {
            $s = @utf8_decode($s); // last resort: ISO-8859-1 == WinAnsi for our range
        }
        if ($s === false || $s === null) {
            $s = (string) $string;
        }
        // Escape PDF literal-string special characters
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $s);
    }
}
?>
