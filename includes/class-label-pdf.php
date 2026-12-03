<?php
/**
 * My_IAPSNJ_Label_Pdf
 *
 * A dependency-free PDF writer for Avery 5160 address labels (3 columns x 10
 * rows on US Letter) used by the Reports screens. It writes text only, in the
 * built-in Helvetica font with WinAnsi encoding, so accented names print
 * correctly without bundling a font. Not a general PDF library.
 *
 * The geometry (points, 72 per inch) is the one tuned on the printer:
 * 189 x 72 labels, 23 left margin, 52 top margin, 12 between columns.
 */

defined( 'ABSPATH' ) || exit;

final class My_IAPSNJ_Label_Pdf {

    const PAGE_WIDTH  = 612;
    const PAGE_HEIGHT = 792;

    const LABEL_WIDTH     = 189;
    const LABEL_HEIGHT    = 72;
    const COLUMNS         = 3;
    const ROWS            = 10;
    const LEFT_MARGIN     = 23;
    const TOP_MARGIN      = 52;
    const COLUMN_SPACING  = 12;
    const LABELS_PER_PAGE = 30;

    /** Longest line that fits a label at 9 pt / 7 pt (Helvetica averages about half the point size per character). */
    const MAX_CHARS_NAME  = 40;
    const MAX_CHARS_SMALL = 52;

    /** @var string[] content stream of each page */
    private array $pages = [];

    /** @var int labels placed so far */
    private int $count = 0;

    /**
     * Place the next label (left to right, top to bottom, new page after 30).
     *
     * @param string[] $lines [ type, name, street, "City, ST ZIP" ]; empty lines are skipped
     */
    public function add_label( array $lines ): void {
        if ( $this->count % self::LABELS_PER_PAGE === 0 ) {
            $this->pages[] = '';
        }
        $slot = $this->count % self::LABELS_PER_PAGE;
        $col  = $slot % self::COLUMNS;
        $row  = intdiv( $slot, self::COLUMNS );
        $x    = self::LEFT_MARGIN + $col * ( self::LABEL_WIDTH + self::COLUMN_SPACING );
        $y    = self::TOP_MARGIN + $row * self::LABEL_HEIGHT;
        $this->count++;

        $lines = array_values( $lines ) + [ '', '', '', '' ];
        // [ offset from the label top, line height, font size, max chars ]
        $layout = [
            [ 2, 4, 7, self::MAX_CHARS_SMALL ],
            [ 10, 5, 9, self::MAX_CHARS_NAME ],
            [ 19, 5, 9, self::MAX_CHARS_NAME ],
            [ 28, 5, 9, self::MAX_CHARS_NAME ],
        ];
        foreach ( $layout as $i => [ $offset, $height, $size, $max ] ) {
            $this->text( $x, $y + $offset, $height, $size, (string) $lines[ $i ], $max );
        }
    }

    public function label_count(): int {
        return $this->count;
    }

    /**
     * The finished PDF (an empty one-page document when no label was added).
     */
    public function render(): string {
        $pages = $this->pages ?: [ '' ];
        $n     = count( $pages );

        // Objects: 1 catalog, 2 pages, 3 font, then a page and its content per page.
        $objects   = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids       = [];
        for ( $i = 0; $i < $n; $i++ ) {
            $kids[] = ( 4 + $i * 2 ) . ' 0 R';
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $n . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        foreach ( $pages as $i => $content ) {
            $page_id    = 4 + $i * 2;
            $content_id = $page_id + 1;
            $objects[ $page_id ]    = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_WIDTH . ' ' . self::PAGE_HEIGHT . '] '
                . '/Resources << /Font << /F1 3 0 R >> >> /Contents ' . $content_id . ' 0 R >>';
            $objects[ $content_id ] = '<< /Length ' . strlen( $content ) . " >>\nstream\n" . $content . "\nendstream";
        }

        $pdf     = "%PDF-1.4\n";
        $offsets = [];
        foreach ( $objects as $id => $body ) {
            $offsets[ $id ] = strlen( $pdf );
            $pdf           .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen( $pdf );
        $pdf .= "xref\n0 " . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n";
        foreach ( $objects as $id => $body ) {
            $pdf .= sprintf( "%010d 00000 n \n", $offsets[ $id ] );
        }
        $pdf .= "trailer\n<< /Size " . ( count( $objects ) + 1 ) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }

    /**
     * Stream the PDF to the browser (inline) and stop. For admin-ajax
     * handlers that have already checked the nonce and the capability.
     */
    public function send( string $filename ): void {
        $body = $this->render();
        while ( ob_get_level() ) {
            ob_end_clean();
        }
        nocache_headers();
        header( 'Content-Type: application/pdf' );
        header( 'Content-Disposition: inline; filename="' . sanitize_file_name( $filename ) . '"' );
        header( 'Content-Length: ' . strlen( $body ) );
        header( 'X-Content-Type-Options: nosniff' );
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF
        exit;
    }

    // -----------------------------------------------------------------------

    /**
     * One line of text; $y is the top of the line box measured down from the
     * top of the page, $height the line box height.
     */
    private function text( int $x, int $y, int $height, int $size, string $text, int $max_chars ): void {
        $text = trim( $text );
        if ( $text === '' ) {
            return;
        }
        $page = count( $this->pages ) - 1;
        $this->pages[ $page ] .= "BT\n/F1 {$size} Tf\n{$x} " . ( self::PAGE_HEIGHT - $y - $height ) . " Td\n(" . self::encode( $text, $max_chars ) . ") Tj\nET\n";
    }

    /**
     * UTF-8 → WinAnsi (Windows-1252), clipped to $max_chars characters and
     * escaped for a PDF string. Characters WinAnsi lacks become "?".
     */
    public static function encode( string $text, int $max_chars = 0 ): string {
        $text = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $text );
        if ( $max_chars > 0 && function_exists( 'mb_substr' ) ) {
            $text = mb_substr( $text, 0, $max_chars, 'UTF-8' );
        }
        $converted = false;
        if ( function_exists( 'iconv' ) ) {
            $converted = @iconv( 'UTF-8', 'Windows-1252//TRANSLIT', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        if ( $converted === false && function_exists( 'mb_convert_encoding' ) ) {
            $converted = mb_convert_encoding( $text, 'Windows-1252', 'UTF-8' );
        }
        if ( ! is_string( $converted ) ) {
            $converted = (string) preg_replace( '/[^\x20-\x7E]/', '?', $text );
        }
        return str_replace( [ '\\', '(', ')' ], [ '\\\\', '\\(', '\\)' ], $converted );
    }
}
