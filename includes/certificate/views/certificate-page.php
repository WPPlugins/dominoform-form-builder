<?php
/**
 * Certificate page. Variables: $data (certificate data), $pdf_url (PDF download link or '').
 *
 * @package DominoForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$accent = esc_attr( $data['color'] );
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html( 'Certificate - ' . $data['name'] ); ?></title>
	<style>
		@page { size: A4 landscape; margin: 0; }
		* { box-sizing: border-box; }
		body { margin: 0; background: #e5e7eb; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Noto Sans Bengali", "Noto Sans", Helvetica, Arial, sans-serif; color: #111827; }
		.toolbar { display: flex; gap: 10px; justify-content: center; padding: 16px; flex-wrap: wrap; }
		.toolbar a, .toolbar button { background: <?php echo $accent; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>; color: #fff; border: 0; border-radius: 8px; padding: 10px 20px; font-size: 14px; font-weight: 600; text-decoration: none; cursor: pointer; }
		.toolbar .secondary { background: #fff; color: #374151; border: 1px solid #d1d5db; }
		.sheet { width: 297mm; height: 210mm; margin: 0 auto 24px; background: #fdfcf8; position: relative; padding: 8.5mm; box-shadow: 0 10px 30px rgba(0,0,0,.15); }
		.frame { border: 2.1mm solid <?php echo $accent; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>; height: 100%; padding: 3.5mm; }
		.inner { border: 0.4mm solid #ccb061; height: 100%; display: flex; flex-direction: column; align-items: center; text-align: center; padding: 10mm 18mm 8mm; border-top: 3.5mm solid <?php echo $accent; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>; }
		.logo { max-height: 16mm; max-width: 60mm; margin-bottom: 3mm; }
		.issuer { font-size: 13px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; color: #6b7280; }
		.title { font-family: Georgia, "Times New Roman", serif; font-style: italic; font-weight: 700; font-size: 44px; color: <?php echo $accent; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>; margin: 8mm 0 4mm; }
		.lead { font-family: Georgia, "Times New Roman", serif; font-style: italic; font-size: 17px; color: #4b5563; }
		.name { font-size: 34px; font-weight: 700; margin: 5mm 0 2mm; padding: 0 10mm 2mm; border-bottom: 0.3mm solid #ccb061; min-width: 120mm; }
		.quiz { font-size: 22px; font-weight: 700; color: #1f2937; margin: 4mm 0 2mm; }
		.score { font-size: 14px; color: #374151; }
		.footer { margin-top: auto; width: 100%; display: flex; justify-content: space-between; padding: 0 12mm; }
		.footer div { width: 70mm; border-top: 0.3mm solid #9ca3af; padding-top: 2mm; }
		.footer strong { display: block; font-size: 13px; }
		.footer span { font-size: 10px; color: #6b7280; }
		@media print {
			body { background: #fff; }
			.toolbar { display: none; }
			.sheet { margin: 0; box-shadow: none; }
		}
		@media screen and (max-width: 1150px) {
			.sheet { transform: scale(calc(100vw / 1150px)); transform-origin: top center; }
		}
	</style>
</head>
<body>
	<div class="toolbar">
		<?php if ( ! empty( $pdf_url ) ) : ?>
			<a href="<?php echo esc_url( $pdf_url ); ?>"><?php esc_html_e( 'Download PDF', 'dominoform-form-builder' ); ?></a>
			<button type="button" class="secondary" onclick="window.print()"><?php esc_html_e( 'Print', 'dominoform-form-builder' ); ?></button>
		<?php else : ?>
			<button type="button" onclick="window.print()"><?php esc_html_e( 'Print or Save as PDF', 'dominoform-form-builder' ); ?></button>
		<?php endif; ?>
	</div>
	<div class="sheet">
		<div class="frame">
			<div class="inner">
				<?php if ( ! empty( $data['logo'] ) ) : ?>
					<img class="logo" src="<?php echo esc_url( $data['logo'] ); ?>" alt="">
				<?php endif; ?>
				<div class="issuer"><?php echo esc_html( $data['issuer'] ); ?></div>
				<div class="title">Certificate of Completion</div>
				<div class="lead">This is to certify that</div>
				<div class="name"><?php echo esc_html( $data['name'] ); ?></div>
				<div class="lead">has successfully passed</div>
				<div class="quiz"><?php echo esc_html( $data['quiz_title'] ); ?></div>
				<div class="score"><?php echo esc_html( $data['score_line'] ); ?></div>
				<div class="footer">
					<div><strong><?php echo esc_html( $data['date'] ); ?></strong><span>Date of Issue</span></div>
					<div><strong><?php echo esc_html( $data['certificate_id'] ); ?></strong><span>Certificate No.</span></div>
				</div>
			</div>
		</div>
	</div>
</body>
</html>
