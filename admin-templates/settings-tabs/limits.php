<?php
/**
 * Settings — Limits tab.
 *
 * Two fields: max longest edge (px) and max file size (bytes). Both are
 * thresholds used by the bulk scanner (M7) to decide which attachments
 * are candidates for processing — they do NOT cause an attachment to be
 * skipped during processing if it happens to be smaller than the limits.
 *
 * Code-first per house style.
 *
 * @package Tidy_Resize_Images
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

$tri_settings  = Plugin::instance()->get_settings();
$tri_max_edge  = $tri_settings->get_int( OPTION_LIMITS_MAX_EDGE );
$tri_max_bytes = $tri_settings->get_int( OPTION_LIMITS_MAX_BYTES );

printf(
	'<h2>%s</h2><p class="tri-help">%s</p>',
	esc_html__( 'Limits', 'tidy-resize-images' ),
	esc_html__( 'Set the dimensional and file-size thresholds at which images become candidates for processing. These thresholds drive the bulk scanner — they are not enforced as caps on otherwise-good images.', 'tidy-resize-images' )
);

echo '<table class="form-table" role="presentation"><tbody>';

// Max longest edge.
printf(
	'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input name="%1$s" id="%1$s" type="number" min="%3$d" max="%4$d" step="1" value="%5$d" class="small-text" /> %6$s<p class="description">%7$s</p></td></tr>',
	esc_attr( OPTION_LIMITS_MAX_EDGE ),
	esc_html__( 'Max longest edge', 'tidy-resize-images' ),
	esc_attr( (string) EDGE_MIN ),
	esc_attr( (string) EDGE_MAX ),
	esc_attr( (string) $tri_max_edge ),
	esc_html__( 'pixels', 'tidy-resize-images' ),
	esc_html(
		sprintf(
			/* translators: 1: min, 2: max */
			__( 'Images whose longest side exceeds this value are proportionally resized. Range: %1$d – %2$d px.', 'tidy-resize-images' ),
			EDGE_MIN,
			EDGE_MAX
		)
	)
);

// Max file size — stored and edited in bytes, which is unfriendly to type.
// Preset buttons fill common human-friendly values (populate only — they do
// NOT submit the single all-tabs form); the "current value" hint updates
// live so the operator can sanity-check before saving.
$tri_byte_presets = array(
	array(
		'label' => '0.5 MiB',
		'bytes' => 512 * 1024,
	),
	array(
		'label' => '1 MiB',
		'bytes' => 1024 * 1024,
	),
	array(
		'label' => '2 MiB',
		'bytes' => 2 * 1024 * 1024,
	),
	array(
		'label' => '5 MiB',
		'bytes' => 5 * 1024 * 1024,
	),
);

$tri_presets_html = '';

foreach ( $tri_byte_presets as $tri_preset ) {
	if ( $tri_preset['bytes'] >= BYTES_MIN && $tri_preset['bytes'] <= BYTES_MAX ) {
		$tri_presets_html .= sprintf(
			'<button type="button" class="button button-small tri-byte-preset" data-target="%1$s" data-bytes="%2$d">%3$s</button> ',
			esc_attr( OPTION_LIMITS_MAX_BYTES ),
			(int) $tri_preset['bytes'],
			esc_html( $tri_preset['label'] )
		);
	}
}

$tri_bytes_desc = sprintf(
	/* translators: 1: human-readable current value, 2: human-readable min, 3: human-readable max */
	esc_html__( 'Images larger than this become candidates for re-encoding. Current value: %1$s. Range: %2$s – %3$s.', 'tidy-resize-images' ),
	sprintf( '<span class="tri-bytes-human">%s</span>', esc_html( size_format( $tri_max_bytes ) ) ),
	esc_html( size_format( BYTES_MIN ) ),
	esc_html( size_format( BYTES_MAX ) )
);

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $tri_presets_html and $tri_bytes_desc are assembled from esc_*() pieces above.
printf(
	'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>'
	. '<input name="%1$s" id="%1$s" type="number" min="%3$d" max="%4$d" step="1024" value="%5$d" class="regular-text" /> %6$s'
	. '<p style="margin:8px 0 0;"><span class="tri-help">%7$s</span> %8$s</p>'
	. '<p class="description">%9$s</p>'
	. '</td></tr>',
	esc_attr( OPTION_LIMITS_MAX_BYTES ),
	esc_html__( 'Max file size', 'tidy-resize-images' ),
	esc_attr( (string) BYTES_MIN ),
	esc_attr( (string) BYTES_MAX ),
	esc_attr( (string) $tri_max_bytes ),
	esc_html__( 'bytes', 'tidy-resize-images' ),
	esc_html_x( 'Quick-set:', 'label preceding the max file-size preset buttons', 'tidy-resize-images' ),
	$tri_presets_html,
	$tri_bytes_desc
);
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

echo '</tbody></table>';
