<?php
/**
 * Small, dependency-free PDF writer for DominoForm certificates.
 *
 * Draws one A4 landscape page with the 14 standard PDF fonts (no font files are embedded),
 * so it can only show text that fits the Windows-1252 character set. Text outside it, such
 * as Bangla, is detected with can_render() and the caller falls back to the HTML certificate.
 *
 * @package DominoForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Certificate_PDF {

	const PAGE_W = 842; // A4 landscape, in points.
	const PAGE_H = 595;

	/**
	 * Glyph widths (1/1000 em) for character codes 32-255 in WinAnsi encoding.
	 * Taken from metric-compatible fonts, used only to centre text.
	 *
	 * @var array
	 */
	private static $widths = array(
		'Helvetica' => array(
			278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
			556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
			1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
			667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
			333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
			556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 500,
			556, 500, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 500, 611, 500,
			500, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 500, 500, 667,
			278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 552,
			400, 549, 333, 333, 333, 576, 537, 333, 333, 333, 365, 556, 834, 834, 834, 611,
			667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
			722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
			556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278,
			556, 556, 556, 556, 556, 556, 556, 549, 611, 556, 556, 556, 556, 500, 556, 500,
		),
		'Helvetica-Bold' => array(
			278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
			556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
			975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
			667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
			333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
			611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 500,
			556, 500, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 500, 611, 500,
			500, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 500, 500, 667,
			278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 552,
			400, 549, 333, 333, 333, 576, 556, 333, 333, 333, 365, 556, 834, 834, 834, 611,
			722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
			722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
			556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278,
			611, 611, 611, 611, 611, 611, 611, 549, 611, 611, 611, 611, 611, 556, 611, 556,
		),
		'Times-BoldItalic' => array(
			250, 389, 555, 500, 500, 833, 778, 278, 333, 333, 500, 570, 250, 333, 250, 278,
			500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 333, 333, 570, 570, 570, 500,
			832, 667, 667, 667, 722, 667, 667, 722, 778, 389, 500, 667, 611, 889, 722, 722,
			611, 722, 667, 556, 611, 722, 667, 889, 667, 611, 611, 333, 278, 333, 570, 500,
			333, 500, 500, 444, 500, 444, 333, 500, 556, 278, 278, 500, 278, 778, 556, 500,
			500, 500, 389, 389, 278, 556, 444, 667, 500, 444, 389, 348, 220, 348, 570, 500,
			500, 500, 333, 500, 500, 1000, 500, 500, 333, 1000, 556, 333, 944, 500, 611, 500,
			500, 333, 333, 500, 500, 350, 500, 1000, 333, 1000, 389, 333, 722, 500, 389, 611,
			250, 389, 500, 500, 500, 500, 220, 500, 333, 747, 266, 500, 606, 333, 747, 500,
			400, 549, 300, 300, 333, 576, 500, 250, 333, 300, 300, 500, 750, 750, 750, 500,
			667, 667, 667, 667, 667, 667, 944, 667, 667, 667, 667, 667, 389, 389, 389, 389,
			722, 722, 722, 722, 722, 722, 722, 570, 722, 722, 722, 722, 722, 611, 611, 500,
			500, 500, 500, 500, 500, 500, 722, 444, 444, 444, 444, 444, 278, 278, 278, 278,
			500, 556, 500, 500, 500, 500, 500, 549, 500, 556, 556, 556, 556, 444, 500, 444,
		),
		'Times-Italic' => array(
			250, 333, 420, 500, 500, 833, 778, 214, 333, 333, 500, 675, 250, 333, 250, 278,
			500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 333, 333, 675, 675, 675, 500,
			920, 611, 611, 667, 722, 611, 611, 722, 722, 333, 444, 667, 556, 833, 667, 722,
			611, 722, 611, 500, 556, 722, 611, 833, 611, 556, 556, 389, 278, 389, 422, 500,
			333, 500, 500, 444, 500, 444, 278, 500, 500, 278, 278, 444, 278, 722, 500, 500,
			500, 500, 389, 389, 278, 500, 444, 667, 444, 444, 389, 400, 275, 400, 541, 500,
			500, 500, 333, 500, 556, 889, 500, 500, 333, 1000, 500, 333, 944, 500, 556, 500,
			500, 333, 333, 556, 556, 350, 500, 889, 333, 980, 389, 333, 667, 500, 389, 556,
			250, 389, 500, 500, 500, 500, 275, 500, 333, 760, 276, 500, 675, 333, 760, 500,
			400, 549, 300, 300, 333, 576, 523, 250, 333, 300, 310, 500, 750, 750, 750, 500,
			611, 611, 611, 611, 611, 611, 889, 667, 611, 611, 611, 611, 333, 333, 333, 333,
			722, 667, 722, 722, 722, 722, 722, 675, 722, 722, 722, 722, 722, 556, 611, 500,
			500, 500, 500, 500, 500, 500, 667, 444, 444, 444, 444, 444, 278, 278, 278, 278,
			500, 500, 500, 500, 500, 500, 500, 549, 500, 500, 500, 500, 500, 444, 500, 444,
		),
	);

	/** @var string[] Font resource names keyed by base font. */
	private static $font_keys = array(
		'Helvetica'        => 'F1',
		'Helvetica-Bold'   => 'F2',
		'Times-BoldItalic' => 'F3',
		'Times-Italic'     => 'F4',
	);

	/** @var string Content stream being built. */
	private $ops = '';

	/**
	 * Whether every given string can be drawn with the standard fonts.
	 *
	 * @param string[] $strings UTF-8 strings.
	 * @return bool
	 */
	public static function can_render( $strings ) {
		foreach ( (array) $strings as $s ) {
			if ( self::to_winansi( (string) $s ) === null ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Converts UTF-8 to Windows-1252 bytes, or null if a character cannot be represented.
	 *
	 * @param string $s UTF-8 text.
	 * @return string|null
	 */
	private static function to_winansi( $s ) {
		if ( $s === '' ) {
			return '';
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$out  = mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' );
			$back = mb_convert_encoding( $out, 'UTF-8', 'Windows-1252' );
			return ( $back === $s ) ? $out : null;
		}
		if ( function_exists( 'iconv' ) ) {
			$out = @iconv( 'UTF-8', 'Windows-1252', $s ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return ( $out === false ) ? null : $out;
		}
		return preg_match( '/^[\x20-\x7E]*$/', $s ) ? $s : null;
	}

	/**
	 * Width of a string in points.
	 *
	 * @param string $bytes WinAnsi bytes.
	 * @param string $font  Base font name.
	 * @param float  $size  Font size.
	 * @return float
	 */
	private static function text_width( $bytes, $font, $size ) {
		$table = self::$widths[ $font ];
		$total = 0;
		$len   = strlen( $bytes );
		for ( $i = 0; $i < $len; $i++ ) {
			$code   = ord( $bytes[ $i ] );
			$total += ( $code >= 32 ) ? $table[ $code - 32 ] : 500;
		}
		return $total * $size / 1000;
	}

	/**
	 * Escapes WinAnsi bytes for a PDF literal string.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	private static function escape( $bytes ) {
		return strtr( $bytes, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => ' ', "\n" => ' ' ) );
	}

	/**
	 * Converts a #rrggbb colour to PDF "r g b" values.
	 *
	 * @param string $hex Colour.
	 * @return string
	 */
	private static function rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( strlen( $hex ) === 3 ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			$hex = '5b21b6';
		}
		$parts = array_map( 'hexdec', str_split( $hex, 2 ) );
		return sprintf( '%.3F %.3F %.3F', $parts[0] / 255, $parts[1] / 255, $parts[2] / 255 );
	}

	/**
	 * Draws centred text, shrinking it to fit $max_width.
	 *
	 * @param string $text      UTF-8 text.
	 * @param float  $y         Baseline, from the bottom.
	 * @param string $font      Base font name.
	 * @param float  $size      Font size.
	 * @param string $color     #rrggbb.
	 * @param float  $max_width Widest allowed, in points.
	 */
	private function centered( $text, $y, $font, $size, $color, $max_width = 700 ) {
		$bytes = self::to_winansi( (string) $text );
		if ( $bytes === null || $bytes === '' ) {
			return;
		}
		$width = self::text_width( $bytes, $font, $size );
		if ( $width > $max_width ) {
			$size  = $size * $max_width / $width;
			$width = $max_width;
		}
		$x = ( self::PAGE_W - $width ) / 2;
		$this->ops .= sprintf(
			"BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
			self::rgb( $color ),
			self::$font_keys[ $font ],
			$size,
			$x,
			$y,
			self::escape( $bytes )
		);
	}

	/**
	 * Builds the certificate PDF.
	 *
	 * @param array $d Certificate data from DominoForm_Certificate::get_data().
	 * @return string|null PDF bytes, or null when the text cannot be drawn.
	 */
	public static function build( $d ) {
		if ( ! self::can_render( array( $d['name'], $d['quiz_title'], $d['issuer'], $d['date'], $d['certificate_id'], $d['score_line'] ) ) ) {
			return null;
		}

		$pdf    = new self();
		$accent = ! empty( $d['color'] ) ? $d['color'] : '#5b21b6';
		$w      = self::PAGE_W;
		$h      = self::PAGE_H;

		// Background, outer frame, inner hairline and top band.
		$pdf->ops .= '0.992 0.988 0.973 rg 0 0 ' . $w . ' ' . $h . " re f\n";
		$pdf->ops .= self::rgb( $accent ) . " RG 6 w 24 24 " . ( $w - 48 ) . ' ' . ( $h - 48 ) . " re S\n";
		$pdf->ops .= "0.800 0.690 0.380 RG 1.2 w 36 36 " . ( $w - 72 ) . ' ' . ( $h - 72 ) . " re S\n";
		$pdf->ops .= self::rgb( $accent ) . ' rg 36 ' . ( $h - 46 ) . ' ' . ( $w - 72 ) . " 10 re f\n";

		$pdf->centered( strtoupper( $d['issuer'] ), $h - 92, 'Helvetica-Bold', 13, '#6b7280' );
		$pdf->centered( 'Certificate of Completion', $h - 160, 'Times-BoldItalic', 44, $accent );
		$pdf->centered( 'This is to certify that', $h - 212, 'Times-Italic', 17, '#4b5563' );
		$pdf->centered( $d['name'], $h - 272, 'Helvetica-Bold', 34, '#111827', 640 );

		// Gold rule under the name.
		$pdf->ops .= "0.800 0.690 0.380 RG 1 w 250 " . ( $h - 290 ) . " m 592 " . ( $h - 290 ) . " l S\n";

		$pdf->centered( 'has successfully passed', $h - 326, 'Times-Italic', 17, '#4b5563' );
		$pdf->centered( $d['quiz_title'], $h - 366, 'Helvetica-Bold', 22, '#1f2937', 680 );
		$pdf->centered( $d['score_line'], $h - 400, 'Helvetica', 14, '#374151' );

		// Footer: date on the left, certificate number on the right.
		$pdf->ops .= "0.612 0.639 0.686 RG 0.8 w 120 110 m 320 110 l S 522 110 m 722 110 l S\n";
		$pdf->footer_text( $d['date'], 220, 92, 'Helvetica-Bold', 12, '#111827' );
		$pdf->footer_text( 'Date of Issue', 220, 76, 'Helvetica', 9, '#6b7280' );
		$pdf->footer_text( $d['certificate_id'], 622, 92, 'Helvetica-Bold', 12, '#111827' );
		$pdf->footer_text( 'Certificate No.', 622, 76, 'Helvetica', 9, '#6b7280' );

		return $pdf->render( $d );
	}

	/**
	 * Draws text centred on $cx.
	 */
	private function footer_text( $text, $cx, $y, $font, $size, $color ) {
		$bytes = self::to_winansi( (string) $text );
		if ( $bytes === null || $bytes === '' ) {
			return;
		}
		$width = self::text_width( $bytes, $font, $size );
		if ( $width > 200 ) {
			$size  = $size * 200 / $width;
			$width = 200;
		}
		$this->ops .= sprintf(
			"BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
			self::rgb( $color ),
			self::$font_keys[ $font ],
			$size,
			$cx - $width / 2,
			$y,
			self::escape( $bytes )
		);
	}

	/**
	 * Assembles the PDF file.
	 *
	 * @param array $d Certificate data (for the document title).
	 * @return string
	 */
	private function render( $d ) {
		$fonts = '';
		$objs  = array();
		$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objs[2] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
		$font_obj = 5;
		foreach ( self::$font_keys as $base => $key ) {
			$fonts .= '/' . $key . ' ' . $font_obj . ' 0 R ';
			$objs[ $font_obj ] = '<< /Type /Font /Subtype /Type1 /BaseFont /' . $base . ' /Encoding /WinAnsiEncoding >>';
			$font_obj++;
		}
		$objs[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_W . ' ' . self::PAGE_H . '] /Resources << /Font << ' . $fonts . '>> >> /Contents 4 0 R >>';
		$objs[4] = '<< /Length ' . strlen( $this->ops ) . " >>\nstream\n" . $this->ops . "endstream";
		$title   = self::to_winansi( 'Certificate - ' . $d['name'] );
		$objs[ $font_obj ] = '<< /Title (' . self::escape( (string) $title ) . ') /Producer (DominoForm) >>';
		$info_id = $font_obj;
		ksort( $objs );

		$out     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objs as $num => $body ) {
			$offsets[ $num ] = strlen( $out );
			$out .= $num . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref  = strlen( $out );
		$count = count( $objs ) + 1;
		$out  .= "xref\n0 " . $count . "\n0000000000 65535 f \n";
		for ( $i = 1; $i < $count; $i++ ) {
			$out .= sprintf( "%010d 00000 n \n", $offsets[ $i ] );
		}
		$out .= 'trailer << /Size ' . $count . ' /Root 1 0 R /Info ' . $info_id . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $out;
	}
}
