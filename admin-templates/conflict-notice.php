<?php
/**
 * Admin notice listing active competing image-optimization plugins.
 *
 * @var array<string, string> $conflicts Display name of each active conflicting plugin, keyed by plugin path.
 *
 * @package Tidy_Resize_Images
 */

namespace Tidy_Resize_Images;

defined( 'ABSPATH' ) || die();

if ( empty( $conflicts ) || ! is_array( $conflicts ) ) {
	return;
}

$tri_names_html = '';
foreach ( $conflicts as $tri_conflict_name ) {
	$tri_names_html .= sprintf( '<li><strong>%s</strong></li>', esc_html( $tri_conflict_name ) );
}

printf(
	'<div class="notice notice-warning"><p>%1$s</p><ul class="ul-disc">%2$s</ul><p>%3$s</p></div>',
	esc_html(
		sprintf(
			/* translators: %s: the plugin's name, Tidy Resize Images */
			__( '%s found these image optimization plugins active alongside it. Running more than one image processor can cause unexpected results. It will not deactivate them; that decision is yours.', 'tidy-resize-images' ),
			PLUGIN_NAME
		)
	),
	wp_kses_post( $tri_names_html ),
	esc_html__( 'Visit Plugins to deactivate any that you no longer need.', 'tidy-resize-images' )
);
